<?php

namespace App\Services;

use App\Audit\AuditAction;
use App\Audit\AuditEventData;
use App\Audit\AuditReason;
use App\Audit\AuditRecorder;
use App\Audit\AuditScopeResolver;
use App\Exceptions\AuditValidationException;
use App\Exceptions\AuditWriteException;
use App\Exceptions\ClaveCierreInvalidaException;
use App\Models\Apuesta;
use App\Models\CierreCaja;
use App\Models\ExchangeRate;
use App\Models\Pago;
use App\Models\Taquilla;
use App\Models\User;
use App\Support\ReversalPairQuery;
use Illuminate\Support\Facades\DB;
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
    ];

    public function __construct(
        private AuditRecorder $recorder,
        private AuditScopeResolver $scopeResolver,
        private ClaveOperativaService $clavesOperativas,
    ) {}

    /**
     * Ejecutar el cierre de caja de una taquilla (máquina).
     *
     * El período abarca [fecha_inicio, fecha_fin):
     *  - fecha_fin = now()
     *  - fecha_inicio = fecha_fin del último cierre de la taquilla, o la
     *    fecha_hora de su primera apuesta, o now() si no tiene actividad.
     *
     * Ventas: apuestas con estado != 'anulada' por fecha_hora.
     * Egresos: pagos tipo 'egreso' y 'devolucion' por created_at.
     * Efectivo por moneda = ventas - egresos.
     *
     * Arqueo opcional: si se indica el efectivo contado, se persiste y se
     * calcula la diferencia por moneda (faltante_sobrante_X = arqueo_X -
     * total_efectivo_X); si se omite, arqueo y diferencia quedan nulos.
     *
     * Un cierre por día calendario (AD-2/AD-3): si ya existe el cierre de hoy
     * (fecha_fin ∈ [startOfDay, +1d) en America/Caracas), el llamado es un
     * RE-CIERRE: exige la clave activa del ancestro más cercano de la taquilla
     * (agencia → grupo → banca → master → super_master). La taquilla no tiene
     * clave propia. La validación actualiza la misma fila (extiende fecha_fin
     * a now(), recalcula desde el fecha_inicio ORIGINAL, refresca
     * arqueo/desglose y registra reclosed_by/reclosed_at; fecha_inicio y
     * created_by quedan intactos). La clave nunca se persiste ni se expone.
     *
     * Auditoría (WU-5a): la creación emite `cierre.created` P1 best-effort;
     * el re-cierre emite `cierre.reclosed` P0 fail-closed con before/after y
     * motivo obligatorio. En ambos casos el scope sale de la taquilla y la
     * clave de cierre nunca entra al evento.
     *
     * @return array{cierre: CierreCaja, reclosed: bool} la fila y si fue un
     *                                                   re-cierre (true) o la creación del día (false)
     *
     * @throws \RuntimeException si no existe tasa, falta la clave en un
     *                           re-cierre o la clave no valida
     * @throws AuditValidationException si el re-cierre no trae motivo válido
     * @throws AuditWriteException si falla la escritura P0 de auditoría
     */
    public function crearCierre(
        int $taquillaId,
        int $userId,
        ?float $arqueoBs = null,
        ?float $arqueoUsd = null,
        ?string $clave = null,
        ?string $reasonCode = null,
        ?string $reasonText = null,
    ): array {
        // La validación de clave (y sus intentos/lockout) corre FUERA de la
        // transacción del cierre: si el cierre revierte, el intento fallido
        // debe persistir igualmente.
        $cierreHoyPrevio = $this->resolveCierreHoy($taquillaId);
        $validacion = null;

        if ($cierreHoyPrevio !== null) {
            try {
                if ($clave === null || $clave === '') {
                    throw new ClaveCierreInvalidaException(
                        ClaveCierreInvalidaException::SIN_CLAVE,
                        null,
                        null,
                        null,
                        'La clave de cierre es obligatoria para re-cerrar el día.',
                    );
                }

                $validacion = $this->validarClaveCierre($taquillaId, $clave, User::find($userId));
            } catch (ClaveCierreInvalidaException $e) {
                $this->auditarFalloClave($taquillaId, $e);

                throw $e;
            }
        }

        return DB::transaction(function () use ($taquillaId, $userId, $arqueoBs, $arqueoUsd, $reasonCode, $reasonText, $validacion) {
            $tasa = $this->resolverTasa();
            $fechaFin = now();

            $taquilla = Taquilla::find($taquillaId);
            $scope = $taquilla !== null ? $this->scopeResolver->forModel($taquilla) : null;
            $reason = is_string($reasonCode) ? AuditReason::tryFrom($reasonCode) : null;

            $cierreHoy = $this->resolveCierreHoy($taquillaId);

            // Re-cierre del día (AD-3): actualiza la fila dentro de la misma
            // transacción; la clave se valida ANTES de tocar la fila.
            if ($cierreHoy) {
                if ($validacion === null) {
                    // Otro proceso creó el cierre del día después de la
                    // pre-validación: se pide reintentar para validar la clave
                    // y persistir los intentos fuera de esta transacción.
                    throw new \RuntimeException('El cierre del día cambió durante la operación; vuelve a intentarlo.');
                }

                $claveEntidadTipo = (string) ($validacion['origen']['tipo'] ?? '');
                $claveEntidadId = (int) ($validacion['origen']['id'] ?? 0);

                $totales = $this->calcularTotales($taquillaId, $cierreHoy->fecha_inicio, $fechaFin);
                $before = $this->auditSnapshot($cierreHoy);

                $cierreHoy->update($this->atributosTotales($totales, $tasa, $arqueoBs, $arqueoUsd) + [
                    'fecha_fin' => $fechaFin,
                    'reclosed_by' => $userId,
                    'reclosed_at' => $fechaFin,
                ]);

                $cierre = $cierreHoy->refresh();

                // P0 fail-closed: el motivo se valida aquí, dentro de la misma
                // transacción; un motivo faltante/inválido o un fallo de inserción
                // revierte la actualización del cierre.
                $evento = (new AuditEventData(
                    action: AuditAction::CierreReclosed,
                    entityType: 'cierre_caja',
                    entityId: (int) $cierre->getKey(),
                    scope: $scope,
                    before: $before,
                    after: $this->auditSnapshot($cierre),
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
                // auditada con la taquilla cerrada y el dueño de la clave.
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

                return ['cierre' => $cierre, 'reclosed' => true];
            }

            // Primer cierre del día: crea la fila
            $fechaInicio = $this->resolveFechaInicio($taquillaId, $fechaFin);
            $totales = $this->calcularTotales($taquillaId, $fechaInicio, $fechaFin);

            $cierre = CierreCaja::create($this->atributosTotales($totales, $tasa, $arqueoBs, $arqueoUsd) + [
                'taquilla_id' => $taquillaId,
                'fecha_inicio' => $fechaInicio,
                'fecha_fin' => $fechaFin,
                'created_by' => $userId,
            ]);

            // P1 best-effort: un fallo de auditoría no bloquea el cierre.
            $evento = (new AuditEventData(
                action: AuditAction::CierreCreated,
                entityType: 'cierre_caja',
                entityId: (int) $cierre->getKey(),
                scope: $scope,
                before: null,
                after: $this->auditSnapshot($cierre),
                context: ['reclosed' => false, 'taquilla_id' => $taquillaId],
            ))->withReason($reason, $reasonText);

            $this->recorder->bestEffort(AuditAction::CierreCreated, $evento);

            return ['cierre' => $cierre, 'reclosed' => false];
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
     * actualizar una fila de cierre (AD-3): mismos cálculos en ambas ramas.
     *
     * @return array<string, mixed>
     */
    private function atributosTotales(array $totales, ExchangeRate $tasa, ?float $arqueoBs, ?float $arqueoUsd): array
    {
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
            'faltante_sobrante_bs' => $arqueoBs !== null
                ? round($arqueoBs - $totales['total_efectivo_bs'], 2)
                : null,
            'faltante_sobrante_usd' => $arqueoUsd !== null
                ? round($arqueoUsd - $totales['total_efectivo_usd'], 2)
                : null,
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

            if ($value instanceof \DateTimeInterface) {
                $value = $value->format('Y-m-d H:i:s');
            }

            $snapshot[$field] = $value;
        }

        return $snapshot;
    }

    /**
     * Detectar el cierre del día calendario de la taquilla (AD-2): rango
     * explícito [startOfDay, +1d) sobre fecha_fin en America/Caracas
     * (no `whereDate`, que compara el valor crudo UTC y desplaza el día).
     * Con varias filas demo el mismo día se toma la última por fecha_fin
     * (y por id como desempate).
     */
    public function resolveCierreHoy(int $taquillaId): ?CierreCaja
    {
        $inicio = now()->startOfDay();
        $fin = $inicio->copy()->addDay();

        return CierreCaja::where('taquilla_id', $taquillaId)
            ->where('fecha_fin', '>=', $inicio)
            ->where('fecha_fin', '<', $fin)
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
     * Resolver la tasa de cambio del cierre (AD-6):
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
     *   (JOIN por apuesta_id) agrupado por metodo_pago (AD-4).
     * - Egresos: pagos tipo egreso, y tipo devolucion cuando su venta NO es un
     *   par de reversión dentro de `[fechaInicio, fechaFin)` (D10), por
     *   created_at. El mismo query filtrado alimenta totales y desglose.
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

        $totalVentasBs = (float) ($ventas->bs ?? 0);
        $totalVentasUsd = (float) ($ventas->usd ?? 0);
        $totalVentasEquiv = (float) ($ventas->equivalente ?? 0);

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
        // D10: un egreso siempre cuenta; una devolución solo cuenta si su
        // venta no es un par de reversión dentro de esta ventana (half-open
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

        $totalEgresosBs = (float) ($egresos->bs ?? 0);
        $totalEgresosUsd = (float) ($egresos->usd ?? 0);

        $desglose = $this->armarDesglose($ventasDesglose, $egresosDesglose);

        // El modelo de comisiones fue retirado (F3b-10c). La columna
        // `comision_bs_equivalent` se conserva por compatibilidad histórica
        // y queda en 0; la distribución de ganancias se consulta en el
        // módulo de participaciones, no se persiste en el cierre.
        return [
            'total_ventas_bs' => round($totalVentasBs, 2),
            'total_ventas_usd' => round($totalVentasUsd, 2),
            'total_ventas_bs_equivalent' => round($totalVentasEquiv, 2),
            'total_egresos_bs' => round($totalEgresosBs, 2),
            'total_egresos_usd' => round($totalEgresosUsd, 2),
            'total_efectivo_bs' => round($totalVentasBs - $totalEgresosBs, 2),
            'total_efectivo_usd' => round($totalVentasUsd - $totalEgresosUsd, 2),
            'desglose_metodos' => $desglose,
            'comision_bs_equivalent' => 0.0,
        ];
    }

    /**
     * Armar el desglose {bs|usd: {metodo: {ventas, egresos, efectivo}}}.
     *
     * Shape fijo (AD-3): los 4 métodos siempre presentes por moneda con
     * ceros. El USD se normaliza íntegro bajo `efectivo` (AD-4): aunque un
     * pago USD se haya registrado con otro método, su monto cae en efectivo.
     */
    private function armarDesglose($ventasDesglose, $egresosDesglose): array
    {
        $desglose = [];
        foreach (['bs', 'usd'] as $moneda) {
            $desglose[$moneda] = [];
            foreach (Pago::METODOS_PAGO as $metodo) {
                $desglose[$moneda][$metodo] = ['ventas' => 0, 'egresos' => 0, 'efectivo' => 0];
            }
        }

        foreach ($ventasDesglose as $row) {
            $metodo = $row->metodo_pago ?? 'efectivo';
            $desglose['bs'][$metodo]['ventas'] += (float) $row->bs;
            $desglose['usd']['efectivo']['ventas'] += (float) $row->usd;
        }

        foreach ($egresosDesglose as $row) {
            $metodo = $row->metodo_pago ?? 'efectivo';
            $desglose['bs'][$metodo]['egresos'] += (float) $row->bs;
            $desglose['usd']['efectivo']['egresos'] += (float) $row->usd;
        }

        foreach (['bs', 'usd'] as $moneda) {
            foreach (Pago::METODOS_PAGO as $metodo) {
                $desglose[$moneda][$metodo]['efectivo'] = round(
                    $desglose[$moneda][$metodo]['ventas'] - $desglose[$moneda][$metodo]['egresos'],
                    2
                );
            }
        }

        return $desglose;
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
     * Rollup semanal de los cierres diarios persistidos (AD-5, solo lectura).
     *
     * La consulta llega pre-escalada por jerarquía (controller); aquí solo se
     * acota al rango [desde, hasta), donde `hasta` ya es exclusivo
     * (fecha_hasta + 1 día), y se agregan totales por moneda, desglose
     * fusionado, ventana cubierta (min/max fecha_fin) y los diarios incluidos
     * ordenados por fecha_fin asc.
     *
     * `cierres[]` expone el shape completo de cada diario (AD-12, Q3):
     * totales por moneda, arqueo, faltante/sobrante, desglose por método y
     * tasa del cierre, para listar e imprimir el reporte por rango. Los
     * totales agregados y `ventana_cubierta` no cambian.
     *
     * Semana sin diarios: totales en 0, arqueo/faltante null, ventana cubierta
     * {null, null, 0} y cierres [].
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

        $totales = [
            'total_ventas_bs' => 0.0,
            'total_ventas_usd' => 0.0,
            'total_ventas_bs_equivalent' => 0.0,
            'total_egresos_bs' => 0.0,
            'total_egresos_usd' => 0.0,
            'total_efectivo_bs' => 0.0,
            'total_efectivo_usd' => 0.0,
            'comision_bs_equivalent' => 0.0,
            'arqueo_efectivo_bs' => null,
            'arqueo_efectivo_usd' => null,
            'faltante_sobrante_bs' => null,
            'faltante_sobrante_usd' => null,
        ];

        // Shape fijo (AD-3) con ceros: mismo esqueleto que armarDesglose([], [])
        $desglose = $this->armarDesglose([], []);

        foreach ($cierres as $cierre) {
            $totales['total_ventas_bs'] += (float) $cierre->total_ventas_bs;
            $totales['total_ventas_usd'] += (float) $cierre->total_ventas_usd;
            $totales['total_ventas_bs_equivalent'] += (float) $cierre->total_ventas_bs_equivalent;
            $totales['total_egresos_bs'] += (float) $cierre->total_egresos_bs;
            $totales['total_egresos_usd'] += (float) $cierre->total_egresos_usd;
            $totales['total_efectivo_bs'] += (float) $cierre->total_efectivo_bs;
            $totales['total_efectivo_usd'] += (float) $cierre->total_efectivo_usd;
            $totales['comision_bs_equivalent'] += (float) ($cierre->comision_bs_equivalent ?? 0);

            foreach (['arqueo_efectivo_bs', 'arqueo_efectivo_usd', 'faltante_sobrante_bs', 'faltante_sobrante_usd'] as $campo) {
                if ($cierre->{$campo} !== null) {
                    $totales[$campo] = ($totales[$campo] ?? 0) + (float) $cierre->{$campo};
                }
            }

            $desgloseCierre = $cierre->desglose_metodos ?? [];
            foreach (['bs', 'usd'] as $moneda) {
                foreach (Pago::METODOS_PAGO as $metodo) {
                    foreach (['ventas', 'egresos', 'efectivo'] as $clave) {
                        $desglose[$moneda][$metodo][$clave] += (float) ($desgloseCierre[$moneda][$metodo][$clave] ?? 0);
                    }
                }
            }
        }

        return [
            'ventana_cubierta' => [
                'desde' => $cierres->min('fecha_fin'),
                'hasta' => $cierres->max('fecha_fin'),
                'cierres_incluidos' => $cierres->count(),
            ],
            'total_ventas_bs' => round($totales['total_ventas_bs'], 2),
            'total_ventas_usd' => round($totales['total_ventas_usd'], 2),
            'total_ventas_bs_equivalent' => round($totales['total_ventas_bs_equivalent'], 2),
            'total_egresos_bs' => round($totales['total_egresos_bs'], 2),
            'total_egresos_usd' => round($totales['total_egresos_usd'], 2),
            'total_efectivo_bs' => round($totales['total_efectivo_bs'], 2),
            'total_efectivo_usd' => round($totales['total_efectivo_usd'], 2),
            'comision_bs_equivalent' => round($totales['comision_bs_equivalent'], 2),
            'arqueo_efectivo_bs' => $totales['arqueo_efectivo_bs'] !== null ? round($totales['arqueo_efectivo_bs'], 2) : null,
            'arqueo_efectivo_usd' => $totales['arqueo_efectivo_usd'] !== null ? round($totales['arqueo_efectivo_usd'], 2) : null,
            'faltante_sobrante_bs' => $totales['faltante_sobrante_bs'] !== null ? round($totales['faltante_sobrante_bs'], 2) : null,
            'faltante_sobrante_usd' => $totales['faltante_sobrante_usd'] !== null ? round($totales['faltante_sobrante_usd'], 2) : null,
            'desglose_metodos' => $desglose,
            'cierres' => $cierres->map(fn (CierreCaja $cierre) => [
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
            ])->all(),
        ];
    }

    /**
     * Preview read-only del período actual (AD-8): mismos cálculos que
     * crearCierre pero sin persistir. Usado por GET /cierre/actual.
     *
     * Campo aditivo `cierre_hoy` (AD-11): el cierre del día calendario
     * {id, fecha_inicio, fecha_fin} o null si no existe, para que la UI
     * decida el copy del confirm y solicite la clave en re-cierre.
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
     * Resolver el inicio del período: último cierre → primera apuesta → ahora.
     */
    private function resolveFechaInicio(int $taquillaId, $fechaFin)
    {
        $ultimoCierre = CierreCaja::where('taquilla_id', $taquillaId)
            ->orderByDesc('fecha_fin')
            ->first();

        if ($ultimoCierre?->fecha_fin) {
            return $ultimoCierre->fecha_fin;
        }

        $primeraApuesta = Apuesta::where('taquilla_id', $taquillaId)
            ->orderBy('fecha_hora')
            ->value('fecha_hora');

        if ($primeraApuesta) {
            return $primeraApuesta;
        }

        return $fechaFin;
    }
}
