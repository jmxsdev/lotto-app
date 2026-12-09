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
 * Gasto = premios pagados. El premio se atribuye al período del sorteo/apuesta
 * (no a la fecha de pago), por lo que un premio pagado después actualiza el
 * período original. No persiste asientos: cada consulta recalcula.
 */
final class ParticipacionConsultaService
{
    public function __construct(
        private readonly ParticipacionService $participaciones,
        private readonly DistribuidorGanancias $distribuidor = new DistribuidorGanancias,
    ) {}

    /**
     * @return array{ventas_centavos: int, premios_centavos: int, ganancia_centavos: int}
     */
    public function resumen(Periodo $periodo, ?int $juegoId, Moneda $moneda): array
    {
        $columna = $moneda === Moneda::Bs ? 'amount_bs' : 'amount_usd';

        $ventas = (float) Apuesta::query()
            ->where('estado', '!=', 'anulada')
            ->when($juegoId !== null, fn ($query) => $query->where('juego_id', $juegoId))
            ->whereRaw('COALESCE(sorteo_hora, fecha_hora) BETWEEN ? AND ?', [
                $periodo->desde,
                $periodo->hasta,
            ])
            ->sum($columna);

        $premios = (float) Pago::query()
            ->join('apuestas', 'pagos.apuesta_id', '=', 'apuestas.id')
            ->where('pagos.tipo', 'egreso')
            ->where('apuestas.estado', '!=', 'anulada')
            ->when($juegoId !== null, fn ($query) => $query->where('apuestas.juego_id', $juegoId))
            ->whereRaw('COALESCE(apuestas.sorteo_hora, apuestas.fecha_hora) BETWEEN ? AND ?', [
                $periodo->desde,
                $periodo->hasta,
            ])
            ->sum('pagos.'.$columna);

        $ventasCentavos = (int) round($ventas * 100);
        $premiosCentavos = (int) round($premios * 100);

        return [
            'ventas_centavos' => $ventasCentavos,
            'premios_centavos' => $premiosCentavos,
            'ganancia_centavos' => $ventasCentavos - $premiosCentavos,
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

        $distribucion = $this->distribuidor->distribuir(
            new Monto($resumen['ganancia_centavos'], $moneda),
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
