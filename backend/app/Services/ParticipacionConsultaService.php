<?php

namespace App\Services;

use App\Models\Apuesta;
use App\Models\Pago;
use Lotto\Kernel\Limites\Domain\Moneda;
use Lotto\Kernel\Participaciones\Domain\DistribuidorGanancias;
use Lotto\Kernel\Participaciones\Domain\EntidadRef;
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
 */
final class ParticipacionConsultaService
{
    public function __construct(
        private readonly ParticipacionService $participaciones,
        private readonly DistribuidorGanancias $distribuidor = new DistribuidorGanancias,
    ) {}

    /**
     * Resumen económico del período.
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
        $columna = $moneda === Moneda::Bs ? 'amount_bs' : 'amount_usd';
        $columnaPremio = $moneda === Moneda::Bs ? 'premio_ganado' : 'premio_ganado_usd';

        $base = Apuesta::query()
            ->where('estado', '!=', 'anulada')
            ->when($juegoId !== null, fn ($query) => $query->where('juego_id', $juegoId))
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

    /**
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

        $arbol = $this->participaciones->arbol($raiz, $juegoId, $periodo->fin());

        if ($arbol->asignado->esCero()) {
            return ['resumen' => $resumen, 'distribucion' => []];
        }

        // Diseño I: el nodo raíz del subárbol solo recibe su porcentaje del
        // total (monto_nodo = monto_total * asignado_nodo / 10000). El
        // distribuidor reparte el 100% del monto que recibe entre el nodo y
        // sus hijos, así que primero se escala al asignado de la raíz.
        $montoSubarbol = intdiv($resumen['ganancia_centavos'] * $arbol->asignado->bps, 10_000);

        $distribucion = $this->distribuidor->distribuir(
            new Monto($montoSubarbol, $moneda),
            $arbol,
        );

        $filas = [];

        foreach ($distribucion->asignaciones as $asignacion) {
            $modelo = $this->participaciones->entidad($asignacion->entidad);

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

        return ['resumen' => $resumen, 'distribucion' => $filas];
    }
}
