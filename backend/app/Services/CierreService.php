<?php

namespace App\Services;

use App\Audit\AuditAction;
use App\Audit\AuditActorType;
use App\Audit\AuditEventData;
use App\Audit\AuditReason;
use App\Audit\AuditRecorder;
use App\Audit\AuditScopeResolver;
use App\Exceptions\AuditWriteException;
use App\Exceptions\ClaveCierreInvalidaException;
use App\Models\Apuesta;
use App\Models\CierreCaja;
use App\Models\ExchangeRate;
use App\Models\Pago;
use App\Models\Taquilla;
use App\Models\User;
use App\Support\ReversalPairQuery;
use Carbon\Carbon;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Lotto\Kernel\Cierre\Domain\Arqueo;
use Lotto\Kernel\Cierre\Domain\DesgloseMetodos;
use Lotto\Kernel\Cierre\Domain\InicioPeriodo;
use Lotto\Kernel\Cierre\Domain\PeriodoAlCorregir;
use Lotto\Kernel\Cierre\Domain\RollupCierres;
use Lotto\Kernel\Cierre\Domain\TotalesCierre;
use Lotto\Kernel\Cierre\Domain\VentanaDiaCalendario;
use Lotto\Kernel\ClaveOperativa\Domain\TipoClave;
use Lotto\Kernel\Participaciones\Domain\EntidadRef;

class CierreService
{
    /**
     * Business columns captured in before/after snapshots. Surrogate id and
     * timestamps are intentionally excluded; `clave_cierre` is not a column.
     *
     * @var array<int, string>
     */
    private const AUDIT_SNAPSHOT_FIELDS = [
        'taquilla_id',
        'fecha_inicio',
        'fecha_fin',
        'total_ventas_bs',
        'total_ventas_usd',
        'total_ventas_bs_equivalent',
        'total_egresos_bs',
        'total_egresos_usd',
        'total_efectivo_bs',
        'total_efectivo_usd',
        'comision_bs_equivalent',
        'arqueo_efectivo_bs',
        'arqueo_efectivo_usd',
        'faltante_sobrante_bs',
        'faltante_sobrante_usd',
        'desglose_metodos',
        'exchange_rate_cierre',
        'created_by',
        'reclosed_by',
        'reclosed_at',
        'origen',
        'dia_cierre',
    ];

    public function __construct(
        private AuditRecorder $recorder,
        private AuditScopeResolver $scopeResolver,
        private ClaveOperativaService $clavesOperativas,
    ) {}

    /**
     * Ejecutar un cierre de caja manual de una taquilla (máquina).
     *
     * Cada llamado crea SIEMPRE una fila nueva, aunque ya existan cierres en
     * el día: la caja es compartida y encadenada. El período abarca
     * [fecha_inicio, fecha_fin):
     *  - fecha_fin = now()
     *  - fecha_inicio = fecha_fin del último cierre de la taquilla (cualquier
     *    origen), o la fecha_hora de su primera apuesta anterior al fin, o
     *    now() si no tiene actividad.
     *
     * La resolución del último cierre y la inserción corren en la misma
     * transacción con la fila de la taquilla bloqueada (`lockForUpdate`), de
     * modo que dos operadores concurrentes no creen períodos solapados ni
     * dejen huecos.
     *
     * No se exige clave ni motivo: el PIN queda para corregir un cierre ya
     * emitido (`corregirCierre`).
     *
     * Auditoría: `cierre.created` P1 best-effort; la fila persiste aunque la
     * escritura de auditoría falle.
     *
     * @return array{cierre: CierreCaja, reclosed: bool} la fila creada; el
     *                                                   `reclosed` queda en false por contrato de la API
     *
     * @throws \RuntimeException si no existe tasa de cambio
     */
    public function crearCierre(
        int $taquillaId,
        int $userId,
        ?float $arqueoBs = null,
        ?float $arqueoUsd = null,
    ): array {
        return DB::transaction(function () use ($taquillaId, $userId, $arqueoBs, $arqueoUsd): array {
            $taquilla = Taquilla::whereKey($taquillaId)->lockForUpdate()->first();
            $scope = $taquilla !== null ? $this->scopeResolver->forModel($taquilla) : null;

            $tasa = $this->resolverTasa();
            $fechaFin = now();
            $fechaInicio = $this->resolveFechaInicio($taquillaId, $fechaFin);
            $totales = $this->calcularTotales($taquillaId, $fechaInicio, $fechaFin);

            $cierre = CierreCaja::create($this->atributosTotales($totales, $tasa, $arqueoBs, $arqueoUsd) + [
                'taquilla_id' => $taquillaId,
                'fecha_inicio' => $fechaInicio,
                'fecha_fin' => $fechaFin,
                'created_by' => $userId,
                'origen' => CierreCaja::ORIGEN_MANUAL,
                'dia_cierre' => null,
            ]);

            // P1 best-effort: un fallo de auditoría no bloquea el cierre.
            $this->recorder->bestEffort(AuditAction::CierreCreated, new AuditEventData(
                action: AuditAction::CierreCreated,
                entityType: 'cierre_caja',
                entityId: (int) $cierre->getKey(),
                scope: $scope,
                before: null,
                after: $this->auditSnapshot($cierre),
                context: ['reclosed' => false, 'taquilla_id' => $taquillaId],
            ));

            return ['cierre' => $cierre, 'reclosed' => false];
        });
    }

    /**
     * Corregir un cierre ya emitido (manual o automático).
     *
     * Recalcula totales, desglose y comisión del MISMO período (las fechas no
     * se mueven) y refresca la tasa con la política actual. El arqueo se
     * actualiza solo si la moneda viene en el payload: `null` presente limpia
     * arqueo y diferencia, ausente conserva el valor actual.
     *
     * La clave se valida FUERA de la transacción de actualización para que el
     * intento fallido persista; el fallo se audita fail-closed. La corrección
     * emite `cierre.reclosed` P0 fail-closed con before/after y motivo dentro
     * de la misma transacción: cualquier fallo de auditoría revierte la fila.
     * La clave nunca se persiste ni entra a la auditoría.
     *
     * @param  array<string, mixed>  $arqueoPayload  claves presentes en el request (`arqueo_efectivo_bs`/`_usd`)
     *
     * @throws ClaveCierreInvalidaException si no hay clave, es incorrecta o el actor está bloqueado
     * @throws \RuntimeException si no existe tasa de cambio (sin mutar la fila)
     */
    public function corregirCierre(
        CierreCaja $cierre,
        int $userId,
        string $clave,
        ?string $reasonCode,
        ?string $reasonText,
        array $arqueoPayload,
    ): CierreCaja {
        $taquillaId = (int) $cierre->taquilla_id;

        try {
            $validacion = $this->validarClaveCierre($taquillaId, $clave, User::find($userId));
        } catch (ClaveCierreInvalidaException $e) {
            $this->auditarFalloClave($taquillaId, $e);

            throw $e;
        }

        return DB::transaction(function () use ($cierre, $userId, $reasonCode, $reasonText, $arqueoPayload, $validacion, $taquillaId): CierreCaja {
            $fila = CierreCaja::whereKey($cierre->getKey())->lockForUpdate()->firstOrFail();

            $tasa = $this->resolverTasa();
            $periodo = PeriodoAlCorregir::deFila([
                'fecha_inicio' => $fila->fecha_inicio,
                'fecha_fin' => $fila->fecha_fin,
                'arqueo_efectivo_bs' => $fila->arqueo_efectivo_bs,
                'arqueo_efectivo_usd' => $fila->arqueo_efectivo_usd,
            ]);

            $totales = $this->calcularTotales($taquillaId, $periodo->fechaInicio, $periodo->fechaFin);
            $arqueo = $periodo->resolverArqueo($arqueoPayload);

            $taquilla = Taquilla::find($taquillaId);
            $scope = $taquilla !== null ? $this->scopeResolver->forModel($taquilla) : null;
            $reason = is_string($reasonCode) ? AuditReason::tryFrom($reasonCode) : null;
            $claveEntidadTipo = (string) ($validacion['origen']['tipo'] ?? '');
            $claveEntidadId = (int) ($validacion['origen']['id'] ?? 0);

            $before = $this->auditSnapshot($fila);

            $fila->update($this->atributosTotales($totales, $tasa, $arqueo['arqueo_efectivo_bs'], $arqueo['arqueo_efectivo_usd']) + [
                'reclosed_by' => $userId,
                'reclosed_at' => now(),
            ]);

            $actualizado = $fila->refresh();

            // P0 fail-closed: un motivo faltante/inválido o un fallo de
            // escritura revierte la corrección completa.
            $evento = (new AuditEventData(
                action: AuditAction::CierreReclosed,
                entityType: 'cierre_caja',
                entityId: (int) $actualizado->getKey(),
                scope: $scope,
                before: $before,
                after: $this->auditSnapshot($actualizado),
                context: [
                    'reclosed' => true,
                    'reclosed_by' => $userId,
                    'taquilla_id' => $taquillaId,
                    'clave_entidad_tipo' => $claveEntidadTipo,
                    'clave_entidad_id' => $claveEntidadId,
                ],
            ))->withReason($reason, $reasonText);

            $this->recorder->critical(AuditAction::CierreReclosed, $evento);

            // P1 best-effort: la validación de la clave del ancestro queda
            // auditada con la taquilla corregida y el dueño de la clave.
            $this->recorder->record(AuditAction::ClaveOperativaValidated, new AuditEventData(
                action: AuditAction::ClaveOperativaValidated,
                entityType: 'clave_operativa',
                entityId: $claveEntidadId > 0 ? $claveEntidadId : $taquillaId,
                scope: $scope,
                context: [
                    'taquilla_id' => $taquillaId,
                    'clave_entidad_tipo' => $claveEntidadTipo,
                    'clave_entidad_id' => $claveEntidadId,
                ],
            ));

            return $actualizado;
        });
    }

    /**
     * Cerrar automáticamente el día calendario indicado de una taquilla.
     *
     * El período es [inicio según la cadena, 23:59:59 del día]. Se crea igual
     * si hubo cierres manuales ese día. La fila es fail-closed: fila y
     * auditoría van en la misma transacción; si la escritura de auditoría
     * falla, la fila no se crea y el día queda pendiente.
     *
     * Devuelve `omitido` (sin fila) cuando la cadena ya quedó sellada por un
     * cierre posterior o cuando un cierre existente se solapa con la cola del
     * día: en ese caso la creación rompería la invariante de cadena.
     *
     * @return array{estado: 'creado'|'omitido', motivo: ?string, cierre: ?CierreCaja}
     *
     * @throws \RuntimeException si no existe tasa de cambio posible
     * @throws AuditWriteException si la auditoría no se puede persistir
     */
    public function cerrarDiaAutomatico(Taquilla $taquilla, DateTimeInterface $dia): array
    {
        return DB::transaction(function () use ($taquilla, $dia): array {
            $taquillaId = (int) $taquilla->getKey();

            // Serializa la cadena de la taquilla frente a cierres concurrentes.
            Taquilla::whereKey($taquillaId)->lockForUpdate()->first();

            $fechaFin = Carbon::instance($dia)->setTime(23, 59, 59);
            $ultimoCierre = $this->ultimoCierre($taquillaId);

            if ($ultimoCierre?->fecha_fin !== null && $ultimoCierre->fecha_fin >= $fechaFin) {
                return [
                    'estado' => 'omitido',
                    'motivo' => 'La cadena ya quedó sellada por un cierre posterior.',
                    'cierre' => null,
                ];
            }

            $fechaInicio = $this->resolveFechaInicio($taquillaId, $fechaFin, $ultimoCierre);

            if ($this->existeSolape($taquillaId, $fechaInicio, $fechaFin)) {
                return [
                    'estado' => 'omitido',
                    'motivo' => 'Ya existe un cierre cuyo período se solapa con la cola del día.',
                    'cierre' => null,
                ];
            }

            $tasa = $this->resolverTasa();
            $totales = $this->calcularTotales($taquillaId, $fechaInicio, $fechaFin);

            $cierre = CierreCaja::create($this->atributosTotales($totales, $tasa, null, null) + [
                'taquilla_id' => $taquillaId,
                'fecha_inicio' => $fechaInicio,
                'fecha_fin' => $fechaFin,
                'created_by' => null,
                'origen' => CierreCaja::ORIGEN_AUTOMATICO,
                'dia_cierre' => $fechaFin->toDateString(),
            ]);

            // Fail-closed: sin evidencia persistida no hay fila.
            $this->recorder->criticalPersisted(AuditAction::CierreCreated, new AuditEventData(
                action: AuditAction::CierreCreated,
                entityType: 'cierre_caja',
                entityId: (int) $cierre->getKey(),
                actorType: AuditActorType::System,
                actorLabel: 'system:cierre-automatico',
                scope: $this->scopeResolver->forModel($taquilla),
                before: null,
                after: $this->auditSnapshot($cierre),
                context: [
                    'reclosed' => false,
                    'taquilla_id' => $taquillaId,
                    'origen' => CierreCaja::ORIGEN_AUTOMATICO,
                    'dia_cierre' => $fechaFin->toDateString(),
                ],
            ));

            return ['estado' => 'creado', 'motivo' => null, 'cierre' => $cierre];
        });
    }

    /**
     * Audita un fallo de validación de clave del cierre. Se ejecuta fuera de
     * la transacción que revierte para que el intento quede registrado.
     */
    private function auditarFalloClave(int $taquillaId, ClaveCierreInvalidaException $e): void
    {
        $taquilla = Taquilla::find($taquillaId);
        $scope = $taquilla !== null ? $this->scopeResolver->forModel($taquilla) : null;

        $action = $e->motivo === ClaveCierreInvalidaException::LOCKOUT
            ? AuditAction::ClaveOperativaBlocked
            : AuditAction::ClaveOperativaValidationFailed;

        // Fail-closed: el fallo de clave debe quedar auditado. Si la
        // evidencia no se puede persistir, la operación responde 500 en
        // lugar de ocultar el fallo.
        DB::transaction(function () use ($action, $e, $taquillaId, $scope): void {
            $this->recorder->critical($action, new AuditEventData(
                action: $action,
                entityType: 'clave_operativa',
                entityId: $e->claveEntidadId ?? $taquillaId,
                scope: $scope,
                context: [
                    'taquilla_id' => $taquillaId,
                    'motivo' => $e->motivo,
                    'clave_entidad_tipo' => $e->claveEntidadTipo,
                    'clave_entidad_id' => $e->claveEntidadId,
                    'bloqueada_hasta' => $e->bloqueadaHasta?->format('c'),
                ],
            ));
        });
    }

    /**
     * Atributos comunes de totales/arqueo/desglose/tasa para crear o
     * actualizar una fila de cierre: mismos cálculos en ambas ramas.
     *
     * @return array<string, mixed>
     */
    private function atributosTotales(array $totales, ExchangeRate $tasa, ?float $arqueoBs, ?float $arqueoUsd): array
    {
        $diferencias = Arqueo::diferencias(
            $arqueoBs,
            $arqueoUsd,
            (float) $totales['total_efectivo_bs'],
            (float) $totales['total_efectivo_usd'],
        );

        return [
            'total_ventas_bs' => $totales['total_ventas_bs'],
            'total_ventas_usd' => $totales['total_ventas_usd'],
            'total_ventas_bs_equivalent' => $totales['total_ventas_bs_equivalent'],
            'total_egresos_bs' => $totales['total_egresos_bs'],
            'total_egresos_usd' => $totales['total_egresos_usd'],
            'total_efectivo_bs' => $totales['total_efectivo_bs'],
            'total_efectivo_usd' => $totales['total_efectivo_usd'],
            'comision_bs_equivalent' => $totales['comision_bs_equivalent'],
            'arqueo_efectivo_bs' => $arqueoBs,
            'arqueo_efectivo_usd' => $arqueoUsd,
            'faltante_sobrante_bs' => $diferencias['faltante_sobrante_bs'],
            'faltante_sobrante_usd' => $diferencias['faltante_sobrante_usd'],
            'desglose_metodos' => $totales['desglose_metodos'],
            'exchange_rate_cierre' => $tasa->rate,
        ];
    }

    /**
     * Safe before/after snapshot of a closure row for the audit trail.
     *
     * The surrogate id and the Eloquent timestamps are excluded; the closing
     * key is never part of the model. Dates are serialized as stable strings
     * so both sides of the diff share the same shape.
     *
     * @return array<string, mixed>
     */
    private function auditSnapshot(CierreCaja $cierre): array
    {
        $snapshot = [];

        foreach (self::AUDIT_SNAPSHOT_FIELDS as $field) {
            $value = $cierre->getAttribute($field);

            if ($value instanceof DateTimeInterface) {
                $value = $value->format('Y-m-d H:i:s');
            }

            $snapshot[$field] = $value;
        }

        return $snapshot;
    }

    /**
     * Detectar el último cierre del día calendario de la taquilla: rango
     * explícito [inicio del día, +1d) sobre fecha_fin en la zona del instante
     * (no `whereDate`, que compara el valor crudo UTC y desplaza el día).
     * Con varias filas el mismo día se toma la última por fecha_fin (y por id
     * como desempate).
     *
     * Es informativo: ya no implica que el próximo cierre sea un re-cierre.
     */
    public function resolveCierreHoy(int $taquillaId): ?CierreCaja
    {
        $ventana = VentanaDiaCalendario::delInstante(now());

        return CierreCaja::where('taquilla_id', $taquillaId)
            ->where('fecha_fin', '>=', $ventana->inicio)
            ->where('fecha_fin', '<', $ventana->fin)
            ->orderByDesc('fecha_fin')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Valida la clave de cierre contra el ancestro más cercano con clave
     * activa (agencia → grupo → banca → master → super_master) en el árbol de
     * la taquilla. No se usan claves legacy de usuarios.
     *
     * @return array{valida: true, origen: array{tipo: string, id: int}}
     *
     * @throws \RuntimeException si la taquilla no existe
     * @throws ClaveCierreInvalidaException si no hay clave, es incorrecta o
     *                                      el actor está bloqueado
     */
    public function validarClaveCierre(int $taquillaId, string $clave, ?User $actor = null): array
    {
        $taquilla = Taquilla::find($taquillaId);

        if (! $taquilla) {
            throw new \RuntimeException('Taquilla no encontrada.');
        }

        if ($actor === null) {
            throw new ClaveCierreInvalidaException(
                ClaveCierreInvalidaException::SIN_CLAVE,
                null,
                null,
                null,
                'No hay una clave de cierre configurada para esta taquilla ni sus ancestros.',
            );
        }

        $entidad = new EntidadRef('taquilla', (int) $taquilla->id);

        return $this->clavesOperativas->validarParaCierre($entidad, TipoClave::CierreCaja, $clave, $actor);
    }

    /**
     * Resolver la tasa de cambio del cierre:
     * activa primero, si no hay activa se usa la última por reference_date
     * (fallback), y solo se lanza excepción si no existe ninguna tasa.
     *
     * @throws \RuntimeException si no hay tasa alguna (activa ni histórica)
     */
    private function resolverTasa(): ExchangeRate
    {
        $activa = ExchangeRate::where('is_active', true)->first();

        if ($activa) {
            return $activa;
        }

        $ultima = ExchangeRate::orderByDesc('reference_date')->orderByDesc('id')->first();

        if (! $ultima) {
            throw new \RuntimeException('No hay tasa de cambio activa para realizar el cierre.');
        }

        return $ultima;
    }

    /**
     * Calcular totales y desglose por método de pago del período.
     *
     * - Ventas: apuestas no anuladas (sin soft-delete) por fecha_hora;
     *   el desglose de ventas sale de los `pagos` ingreso de esas apuestas
     *   (JOIN por apuesta_id) agrupado por metodo_pago.
     * - Egresos: pagos tipo egreso, y tipo devolucion cuando su venta NO es un
     *   par de reversión dentro de `[fechaInicio, fechaFin)`, por created_at.
     *   El mismo query filtrado alimenta totales y desglose.
     * - El USD se contabiliza íntegro bajo `efectivo` en el desglose.
     * - Neto por moneda = ventas - egresos.
     *
     * @return array<string, float|array>
     */
    private function calcularTotales(int $taquillaId, $fechaInicio, $fechaFin): array
    {
        $ventas = Apuesta::where('taquilla_id', $taquillaId)
            ->where('estado', '!=', 'anulada')
            ->where('fecha_hora', '>=', $fechaInicio)
            ->where('fecha_hora', '<', $fechaFin)
            ->selectRaw('SUM(amount_bs) as bs, SUM(amount_usd) as usd, SUM(total_bs_equivalent) as equivalente')
            ->first();

        $ventasDesglose = Apuesta::where('apuestas.taquilla_id', $taquillaId)
            ->where('apuestas.estado', '!=', 'anulada')
            ->where('apuestas.fecha_hora', '>=', $fechaInicio)
            ->where('apuestas.fecha_hora', '<', $fechaFin)
            ->join('pagos', 'pagos.apuesta_id', '=', 'apuestas.id')
            ->where('pagos.tipo', 'ingreso')
            ->groupBy('pagos.metodo_pago')
            ->selectRaw('pagos.metodo_pago as metodo_pago, SUM(pagos.amount_bs) as bs, SUM(pagos.amount_usd) as usd')
            ->get();

        // Los ingresos (cobro de apuestas) no forman parte de los egresos.
        // Un egreso siempre cuenta; una devolución solo cuenta si su venta no
        // es un par de reversión dentro de esta ventana (half-open
        // [fechaInicio, fechaFin), igual que las ventas del cierre).
        $egresosQuery = Pago::where('taquilla_id', $taquillaId)
            ->where(function ($q) use ($fechaInicio, $fechaFin) {
                $q->where('pagos.tipo', 'egreso')
                    ->orWhere(function ($devolucion) use ($fechaInicio, $fechaFin) {
                        $devolucion->where('pagos.tipo', 'devolucion');

                        ReversalPairQuery::aplicar($devolucion, $fechaInicio, $fechaFin, true);
                    });
            })
            ->where('created_at', '>=', $fechaInicio)
            ->where('created_at', '<', $fechaFin);

        $egresos = (clone $egresosQuery)
            ->selectRaw('SUM(amount_bs) as bs, SUM(amount_usd) as usd')
            ->first();

        $egresosDesglose = (clone $egresosQuery)
            ->groupBy('metodo_pago')
            ->selectRaw('metodo_pago, SUM(amount_bs) as bs, SUM(amount_usd) as usd')
            ->get();

        $desglose = DesgloseMetodos::armar(
            $this->filasDeDesglose($ventasDesglose),
            $this->filasDeDesglose($egresosDesglose),
        );

        // El modelo de comisiones fue retirado: la columna
        // `comision_bs_equivalent` se conserva por compatibilidad histórica y
        // queda en 0; la distribución de ganancias se consulta en el módulo
        // de participaciones, no se persiste en el cierre.
        return TotalesCierre::calcular(
            ventasBs: (float) ($ventas->bs ?? 0),
            ventasUsd: (float) ($ventas->usd ?? 0),
            ventasEquivalente: (float) ($ventas->equivalente ?? 0),
            egresosBs: (float) ($egresos->bs ?? 0),
            egresosUsd: (float) ($egresos->usd ?? 0),
            desgloseMetodos: $desglose,
        );
    }

    /**
     * Frontera de persistencia: fila Eloquent → arreglo para el dominio.
     *
     * @param  Collection<int, Model>  $filas
     * @return array<int, array{metodo_pago: ?string, bs: float, usd: float}>
     */
    private function filasDeDesglose($filas): array
    {
        return $filas->map(fn ($fila): array => [
            'metodo_pago' => $fila->metodo_pago,
            'bs' => (float) ($fila->bs ?? 0),
            'usd' => (float) ($fila->usd ?? 0),
        ])->all();
    }

    /**
     * Listar cierres de una consulta pre-escalada por jerarquía (controller).
     */
    public function listarCierres($query, int $perPage = 20)
    {
        return $query->with(['taquilla.grupo.banca', 'creador'])
            ->orderByDesc('fecha_fin')
            ->paginate($perPage);
    }

    /**
     * Rollup por rango de los cierres persistidos (solo lectura).
     *
     * La consulta llega pre-escalada por jerarquía (controller); aquí solo se
     * acota al rango [desde, hasta), donde `hasta` ya es exclusivo
     * (fecha_hasta + 1 día). Agrega TODAS las filas del rango —manuales
     * múltiples del mismo día y automáticas en ceros incluidas— sin cambio de
     * shape.
     *
     * @return array<string, mixed>
     */
    public function reporteSemanal($query, $desde, $hasta): array
    {
        $cierres = (clone $query)
            ->where('fecha_fin', '>=', $desde)
            ->where('fecha_fin', '<', $hasta)
            ->orderBy('fecha_fin')
            ->get();

        return RollupCierres::agregar($cierres->map(fn (CierreCaja $cierre): array => $this->filaDeCierre($cierre))->all());
    }

    /**
     * Frontera de persistencia: modelo → arreglo para el rollup.
     *
     * @return array<string, mixed>
     */
    private function filaDeCierre(CierreCaja $cierre): array
    {
        return [
            'id' => $cierre->id,
            'taquilla_id' => $cierre->taquilla_id,
            'fecha_inicio' => $cierre->fecha_inicio,
            'fecha_fin' => $cierre->fecha_fin,
            'total_ventas_bs' => $cierre->total_ventas_bs,
            'total_ventas_usd' => $cierre->total_ventas_usd,
            'total_ventas_bs_equivalent' => $cierre->total_ventas_bs_equivalent,
            'total_egresos_bs' => $cierre->total_egresos_bs,
            'total_egresos_usd' => $cierre->total_egresos_usd,
            'total_efectivo_bs' => $cierre->total_efectivo_bs,
            'total_efectivo_usd' => $cierre->total_efectivo_usd,
            'comision_bs_equivalent' => $cierre->comision_bs_equivalent,
            'arqueo_efectivo_bs' => $cierre->arqueo_efectivo_bs,
            'arqueo_efectivo_usd' => $cierre->arqueo_efectivo_usd,
            'faltante_sobrante_bs' => $cierre->faltante_sobrante_bs,
            'faltante_sobrante_usd' => $cierre->faltante_sobrante_usd,
            'desglose_metodos' => $cierre->desglose_metodos,
            'exchange_rate_cierre' => $cierre->exchange_rate_cierre,
        ];
    }

    /**
     * Preview read-only del período actual: mismos cálculos que crearCierre
     * pero sin persistir. Usado por GET /cierre/actual.
     *
     * Campo `cierre_hoy` (informativo): el último cierre con fecha_fin en el
     * día calendario de la taquilla, o null.
     *
     * @return array<string, mixed>
     *
     * @throws \RuntimeException si no existe ninguna tasa de cambio
     */
    public function previsualizar(int $taquillaId): array
    {
        $tasa = $this->resolverTasa();
        $fechaFin = now();
        $fechaInicio = $this->resolveFechaInicio($taquillaId, $fechaFin);
        $totales = $this->calcularTotales($taquillaId, $fechaInicio, $fechaFin);

        $cierreHoy = $this->resolveCierreHoy($taquillaId);

        return [
            'taquilla_id' => $taquillaId,
            'fecha_inicio' => $fechaInicio,
            'fecha_fin' => $fechaFin,
            'exchange_rate' => $tasa->rate,
            'cierre_hoy' => $cierreHoy !== null ? [
                'id' => $cierreHoy->id,
                'fecha_inicio' => $cierreHoy->fecha_inicio,
                'fecha_fin' => $cierreHoy->fecha_fin,
            ] : null,
        ] + $totales;
    }

    /**
     * Último cierre de la taquilla por fecha_fin (y por id como desempate).
     */
    private function ultimoCierre(int $taquillaId): ?CierreCaja
    {
        return CierreCaja::where('taquilla_id', $taquillaId)
            ->orderByDesc('fecha_fin')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * ¿Existe un cierre cuyo período se solapa con [inicio, fin)?
     */
    private function existeSolape(int $taquillaId, $inicio, $fin): bool
    {
        return CierreCaja::where('taquilla_id', $taquillaId)
            ->where('fecha_inicio', '<', $fin)
            ->where('fecha_fin', '>', $inicio)
            ->exists();
    }

    /**
     * Resolver el inicio del período: último cierre → primera apuesta
     * anterior al fin → el propio fin.
     */
    private function resolveFechaInicio(int $taquillaId, $fechaFin, ?CierreCaja $ultimoCierre = null)
    {
        $ultimo = $ultimoCierre ?? $this->ultimoCierre($taquillaId);

        $primeraApuesta = Apuesta::where('taquilla_id', $taquillaId)
            ->where('fecha_hora', '<', $fechaFin)
            ->orderBy('fecha_hora')
            ->first()?->fecha_hora;

        return InicioPeriodo::resolver($ultimo?->fecha_fin, $primeraApuesta, $fechaFin);
    }
}
