<?php

namespace App\Services;

use App\Models\Apuesta;
use App\Models\Pago;
use Lotto\Kernel\Compartido\Domain\Moneda;
use Lotto\Kernel\Jerarquia\Domain\EntidadRef;
use Lotto\Kernel\Participaciones\Domain\Distribucion;
use Lotto\Kernel\Participaciones\Domain\DistribuidorGanancias;
use Lotto\Kernel\Participaciones\Domain\Monto;
use Lotto\Kernel\Participaciones\Domain\Periodo;

/**
 * Consulta de ganancias y distribución de participación.
 *
 * Gasto = premios devengados: el premio se registra en `detalle_apuestas` al
 * marcar el ticket como ganador, aunque después quede vencido o no se reclame.
 * El premio se atribuye al período del sorteo/apuesta (no a la fecha de pago),
 * por lo que un pago posterior actualiza el período original. No persiste
 * asientos: cada consulta recalcula.
 *
 * Hay dos lecturas distintas:
 * - `consulta()`: participación asignada. Reparte la ganancia total del
 *   sistema desde el `super_master` y proyecta la tajada del subárbol
 *   consultado, con los porcentajes relativos de cada padre.
 * - `consultaGenerada()`: reporte de la ganancia generada solo por las
 *   taquillas del subárbol consultado, repartida internamente con esos
 *   mismos porcentajes relativos.
 */
final class ParticipacionConsultaService
{
    public function __construct(
        private readonly ParticipacionService $participaciones,
        private readonly ArbolEntidadesService $arbol = new ArbolEntidadesService,
        private readonly DistribuidorGanancias $distribuidor = new DistribuidorGanancias,
    ) {}

    /**
     * Resumen económico del sistema en el período.
     *
     * `premios_*` es el monto PAGADO (lo único visible en la consulta).
     * `premios_totales_*` incluye todos los premios ganados, pagados o no;
     * la ganancia se calcula siempre contra ese total para que un premio
     * vencido/impago no se reparta y el efectivo quede en la agencia.
     * `premios_vencidos_*` queda solo para auditoría/registro interno.
     *
     * @return array{
     *     ventas_centavos: int,
     *     premios_centavos: int,
     *     premios_totales_centavos: int,
     *     premios_vencidos_centavos: int,
     *     ganancia_centavos: int
     * }
     */
    public function resumen(Periodo $periodo, ?int $juegoId, Moneda $moneda): array
    {
        return $this->resumenEnAlcance($periodo, $juegoId, $moneda, null);
    }

    /**
     * Consulta asignada: tajada de la ganancia total del sistema.
     *
     * El árbol se distribuye siempre desde el `super_master` ancestro de la
     * entidad consultada y el resultado se proyecta a ese subárbol, así una
     * rama recibe lo mismo la consultes desde arriba o directamente.
     *
     * @return array{resumen: array<string, int>, distribucion: array<int, array<string, mixed>>}
     */
    public function consulta(
        EntidadRef $raiz,
        Periodo $periodo,
        ?int $juegoId,
        Moneda $moneda,
    ): array {
        $resumen = $this->resumen($periodo, $juegoId, $moneda);

        if ($resumen['ganancia_centavos'] <= 0) {
            return ['resumen' => $resumen, 'distribucion' => []];
        }

        $superMaster = $this->superMasterDe($raiz);

        if ($superMaster === null) {
            return ['resumen' => $resumen, 'distribucion' => []];
        }

        $arbol = $this->participaciones->arbol($superMaster, $juegoId, $periodo->fin());

        $distribucion = $this->distribuidor->distribuir(
            new Monto($resumen['ganancia_centavos'], $moneda),
            $arbol,
        );

        $claves = [$raiz->clave() => true];

        foreach ($this->arbol->descendientes($raiz) as $descendiente) {
            $claves[$descendiente->clave()] = true;
        }

        return [
            'resumen' => $resumen,
            'distribucion' => $this->formatearDistribucion($distribucion, $claves),
        ];
    }

    /**
     * Consulta generada: ganancia de las taquillas del subárbol.
     *
     * A diferencia de `consulta()`, el resumen se limita a las apuestas de
     * las taquillas descendientes de la raíz y el monto repartido es esa
     * ganancia local, sin aplicar el porcentaje efectivo de la raíz sobre
     * el total del sistema.
     *
     * @return array{resumen: array<string, int>, distribucion: array<int, array<string, mixed>>}
     */
    public function consultaGenerada(
        EntidadRef $raiz,
        Periodo $periodo,
        ?int $juegoId,
        Moneda $moneda,
    ): array {
        $resumen = $this->resumenEnAlcance(
            $periodo,
            $juegoId,
            $moneda,
            $this->taquillaIdsDe($raiz),
        );

        if ($resumen['ganancia_centavos'] <= 0) {
            return ['resumen' => $resumen, 'distribucion' => []];
        }

        $arbol = $this->participaciones->arbol($raiz, $juegoId, $periodo->fin());

        $distribucion = $this->distribuidor->distribuir(
            new Monto($resumen['ganancia_centavos'], $moneda),
            $arbol,
        );

        return [
            'resumen' => $resumen,
            'distribucion' => $this->formatearDistribucion($distribucion, null),
        ];
    }

    /**
     * @param  array<int, int>|null  $taquillaIds  null = todo el sistema
     * @return array{
     *     ventas_centavos: int,
     *     premios_centavos: int,
     *     premios_totales_centavos: int,
     *     premios_vencidos_centavos: int,
     *     ganancia_centavos: int
     * }
     */
    private function resumenEnAlcance(
        Periodo $periodo,
        ?int $juegoId,
        Moneda $moneda,
        ?array $taquillaIds,
    ): array {
        $columna = $moneda === Moneda::Bs ? 'amount_bs' : 'amount_usd';
        $columnaPremio = $moneda === Moneda::Bs ? 'premio_ganado' : 'premio_ganado_usd';

        $base = Apuesta::query()
            ->where('estado', '!=', 'anulada')
            ->when($juegoId !== null, fn ($query) => $query->where('juego_id', $juegoId))
            ->when($taquillaIds !== null, fn ($query) => $query->whereIn('taquilla_id', $taquillaIds))
            ->whereRaw('COALESCE(sorteo_hora, fecha_hora) BETWEEN ? AND ?', [
                $periodo->desde,
                $periodo->hasta,
            ]);

        $ventas = (float) (clone $base)->sum($columna);

        $premiosPagados = (float) Pago::query()
            ->join('apuestas', 'pagos.apuesta_id', '=', 'apuestas.id')
            ->where('pagos.tipo', 'egreso')
            ->where('apuestas.estado', '!=', 'anulada')
            ->when($juegoId !== null, fn ($query) => $query->where('apuestas.juego_id', $juegoId))
            ->when($taquillaIds !== null, fn ($query) => $query->whereIn('apuestas.taquilla_id', $taquillaIds))
            ->whereRaw('COALESCE(apuestas.sorteo_hora, apuestas.fecha_hora) BETWEEN ? AND ?', [
                $periodo->desde,
                $periodo->hasta,
            ])
            ->sum('pagos.'.$columna);

        $premiosTotales = (float) (clone $base)
            ->join('detalle_apuestas', 'apuestas.id', '=', 'detalle_apuestas.apuesta_id')
            ->sum('detalle_apuestas.'.$columnaPremio);

        $premiosVencidos = (float) (clone $base)
            ->join('detalle_apuestas', 'apuestas.id', '=', 'detalle_apuestas.apuesta_id')
            ->where('apuestas.estado', 'vencido')
            ->sum('detalle_apuestas.'.$columnaPremio);

        $ventasCentavos = (int) round($ventas * 100);
        $premiosPagadosCentavos = (int) round($premiosPagados * 100);
        $premiosTotalesCentavos = max(
            (int) round($premiosTotales * 100),
            $premiosPagadosCentavos,
        );

        return [
            'ventas_centavos' => $ventasCentavos,
            'premios_centavos' => $premiosPagadosCentavos,
            'premios_totales_centavos' => $premiosTotalesCentavos,
            'premios_vencidos_centavos' => (int) round($premiosVencidos * 100),
            'ganancia_centavos' => $ventasCentavos - $premiosTotalesCentavos,
        ];
    }

    private function superMasterDe(EntidadRef $entidad): ?EntidadRef
    {
        if ($entidad->tipo === 'super_master') {
            return $entidad;
        }

        foreach ($this->arbol->ancestros($entidad) as $ancestro) {
            if ($ancestro->tipo === 'super_master') {
                return $ancestro;
            }
        }

        return null;
    }

    /**
     * @return array<int, int>
     */
    private function taquillaIdsDe(EntidadRef $raiz): array
    {
        if ($raiz->tipo === 'taquilla') {
            return [$raiz->id];
        }

        $ids = [];

        foreach ($this->arbol->descendientes($raiz) as $descendiente) {
            if ($descendiente->tipo === 'taquilla') {
                $ids[] = $descendiente->id;
            }
        }

        return $ids;
    }

    /**
     * @param  array<string, true>|null  $clavesPermitidas  null = todas
     * @return array<int, array<string, mixed>>
     */
    private function formatearDistribucion(Distribucion $distribucion, ?array $clavesPermitidas): array
    {
        $filas = [];

        foreach ($distribucion->asignaciones as $asignacion) {
            if ($clavesPermitidas !== null && ! isset($clavesPermitidas[$asignacion->entidad->clave()])) {
                continue;
            }

            $modelo = $this->arbol->entidad($asignacion->entidad);

            $filas[] = [
                'entidad' => ['tipo' => $asignacion->entidad->tipo, 'id' => $asignacion->entidad->id],
                'nombre' => $modelo?->getAttribute('name'),
                'codigo' => $modelo?->getAttribute('code'),
                'porcentaje_bps' => $asignacion->porcentaje->bps,
                'porcentaje' => $asignacion->porcentaje->aPorcentaje(),
                'monto_centavos' => $asignacion->retenido->centavos,
                'monto' => number_format($asignacion->retenido->centavos / 100, 2, '.', ''),
                'activa' => $asignacion->activa,
            ];
        }

        return $filas;
    }
}
