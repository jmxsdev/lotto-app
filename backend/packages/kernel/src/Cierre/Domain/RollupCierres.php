<?php

namespace Lotto\Kernel\Cierre\Domain;

/**
 * Rollup de los cierres persistidos de un rango.
 *
 * Agrega TODAS las filas del rango (manuales múltiples del mismo día y
 * automáticas en ceros incluidas), fusiona el desglose por método y moneda, y
 * expone la ventana realmente cubierta y el shape completo de cada fila.
 */
final class RollupCierres
{
    /**
     * @var array<int, string>
     */
    private const CAMPOS_DE_FILA = [
        'id',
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
    ];

    /**
     * @var array<int, string>
     */
    private const TOTALES = [
        'total_ventas_bs',
        'total_ventas_usd',
        'total_ventas_bs_equivalent',
        'total_egresos_bs',
        'total_egresos_usd',
        'total_efectivo_bs',
        'total_efectivo_usd',
    ];

    /**
     * @var array<int, string>
     */
    private const ARQUEOS = [
        'arqueo_efectivo_bs',
        'arqueo_efectivo_usd',
        'faltante_sobrante_bs',
        'faltante_sobrante_usd',
    ];

    /**
     * @var array<int, string>
     */
    private const CONCEPTOS = ['ventas', 'egresos', 'efectivo'];

    /**
     * @param  iterable<array<string, mixed>>  $filas
     * @return array<string, mixed>
     */
    public static function agregar(iterable $filas): array
    {
        $totales = array_fill_keys(self::TOTALES, 0.0);
        $totales['comision_bs_equivalent'] = 0.0;

        $arqueos = array_fill_keys(self::ARQUEOS, null);
        $desglose = DesgloseMetodos::armar([], []);

        $desde = null;
        $hasta = null;
        $incluidos = 0;
        $cierres = [];

        foreach ($filas as $fila) {
            $incluidos++;

            foreach (self::TOTALES as $campo) {
                $totales[$campo] += (float) ($fila[$campo] ?? 0);
            }

            $totales['comision_bs_equivalent'] += (float) ($fila['comision_bs_equivalent'] ?? 0);

            foreach (self::ARQUEOS as $campo) {
                if (($fila[$campo] ?? null) !== null) {
                    $arqueos[$campo] = ($arqueos[$campo] ?? 0) + (float) $fila[$campo];
                }
            }

            self::fusionarDesglose($desglose, $fila['desglose_metodos'] ?? null);

            $fechaFin = $fila['fecha_fin'] ?? null;

            if ($fechaFin !== null) {
                $desde = $desde === null || $fechaFin < $desde ? $fechaFin : $desde;
                $hasta = $hasta === null || $fechaFin > $hasta ? $fechaFin : $hasta;
            }

            $cierres[] = self::filaDeCierre($fila);
        }

        return [
            'ventana_cubierta' => [
                'desde' => $desde,
                'hasta' => $hasta,
                'cierres_incluidos' => $incluidos,
            ],
            'total_ventas_bs' => round($totales['total_ventas_bs'], 2),
            'total_ventas_usd' => round($totales['total_ventas_usd'], 2),
            'total_ventas_bs_equivalent' => round($totales['total_ventas_bs_equivalent'], 2),
            'total_egresos_bs' => round($totales['total_egresos_bs'], 2),
            'total_egresos_usd' => round($totales['total_egresos_usd'], 2),
            'total_efectivo_bs' => round($totales['total_efectivo_bs'], 2),
            'total_efectivo_usd' => round($totales['total_efectivo_usd'], 2),
            'comision_bs_equivalent' => round($totales['comision_bs_equivalent'], 2),
            'arqueo_efectivo_bs' => $arqueos['arqueo_efectivo_bs'] === null ? null : round($arqueos['arqueo_efectivo_bs'], 2),
            'arqueo_efectivo_usd' => $arqueos['arqueo_efectivo_usd'] === null ? null : round($arqueos['arqueo_efectivo_usd'], 2),
            'faltante_sobrante_bs' => $arqueos['faltante_sobrante_bs'] === null ? null : round($arqueos['faltante_sobrante_bs'], 2),
            'faltante_sobrante_usd' => $arqueos['faltante_sobrante_usd'] === null ? null : round($arqueos['faltante_sobrante_usd'], 2),
            'desglose_metodos' => $desglose,
            'cierres' => $cierres,
        ];
    }

    /**
     * @param  array<string, array<string, array<string, float|int>>>  $desglose
     * @param  array<string, mixed>|null  $desgloseFila
     */
    private static function fusionarDesglose(array &$desglose, ?array $desgloseFila): void
    {
        foreach (['bs', 'usd'] as $moneda) {
            $metodos = $desgloseFila[$moneda] ?? [];

            foreach (array_unique([...MetodoPago::catalogo(), ...array_keys(is_array($metodos) ? $metodos : [])]) as $metodo) {
                if (! isset($desglose[$moneda][$metodo])) {
                    $desglose[$moneda][$metodo] = ['ventas' => 0, 'egresos' => 0, 'efectivo' => 0];
                }

                foreach (self::CONCEPTOS as $concepto) {
                    $desglose[$moneda][$metodo][$concepto] += (float) ($metodos[$metodo][$concepto] ?? 0);
                }
            }
        }
    }

    /**
     * @param  array<string, mixed>  $fila
     * @return array<string, mixed>
     */
    private static function filaDeCierre(array $fila): array
    {
        $cierre = [];

        foreach (self::CAMPOS_DE_FILA as $campo) {
            $cierre[$campo] = $fila[$campo] ?? null;
        }

        return $cierre;
    }
}
