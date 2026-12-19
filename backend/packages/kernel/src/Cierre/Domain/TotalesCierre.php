<?php

namespace Lotto\Kernel\Cierre\Domain;

/**
 * Totales del período cerrado: ventas, egresos y efectivo por moneda.
 *
 * El efectivo es siempre ventas menos egresos, redondeado a dos decimales.
 * La comisión del período queda en cero: la distribución de ganancias se
 * consulta en el módulo de participaciones y no se persiste en el cierre.
 */
final class TotalesCierre
{
    /**
     * @param  array<string, mixed>  $desgloseMetodos
     * @return array{
     *     total_ventas_bs: float,
     *     total_ventas_usd: float,
     *     total_ventas_bs_equivalent: float,
     *     total_egresos_bs: float,
     *     total_egresos_usd: float,
     *     total_efectivo_bs: float,
     *     total_efectivo_usd: float,
     *     desglose_metodos: array<string, mixed>,
     *     comision_bs_equivalent: float
     * }
     */
    public static function calcular(
        float $ventasBs,
        float $ventasUsd,
        float $ventasEquivalente,
        float $egresosBs,
        float $egresosUsd,
        array $desgloseMetodos,
    ): array {
        return [
            'total_ventas_bs' => round($ventasBs, 2),
            'total_ventas_usd' => round($ventasUsd, 2),
            'total_ventas_bs_equivalent' => round($ventasEquivalente, 2),
            'total_egresos_bs' => round($egresosBs, 2),
            'total_egresos_usd' => round($egresosUsd, 2),
            'total_efectivo_bs' => round($ventasBs - $egresosBs, 2),
            'total_efectivo_usd' => round($ventasUsd - $egresosUsd, 2),
            'desglose_metodos' => $desgloseMetodos,
            'comision_bs_equivalent' => 0.0,
        ];
    }
}
