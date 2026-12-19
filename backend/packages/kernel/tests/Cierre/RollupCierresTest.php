<?php

namespace Lotto\Kernel\Tests\Cierre;

use DateTimeImmutable;
use Lotto\Kernel\Cierre\Domain\RollupCierres;
use PHPUnit\Framework\TestCase;

final class RollupCierresTest extends TestCase
{
    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function fila(array $overrides = []): array
    {
        return array_merge([
            'id' => 1,
            'taquilla_id' => 7,
            'fecha_inicio' => new DateTimeImmutable('2026-08-12 08:00:00'),
            'fecha_fin' => new DateTimeImmutable('2026-08-12 12:00:00'),
            'total_ventas_bs' => '100.00',
            'total_ventas_usd' => '0.00',
            'total_ventas_bs_equivalent' => '100.00',
            'total_egresos_bs' => '0.00',
            'total_egresos_usd' => '0.00',
            'total_efectivo_bs' => '100.00',
            'total_efectivo_usd' => '0.00',
            'comision_bs_equivalent' => '0.00',
            'arqueo_efectivo_bs' => null,
            'arqueo_efectivo_usd' => null,
            'faltante_sobrante_bs' => null,
            'faltante_sobrante_usd' => null,
            'desglose_metodos' => null,
            'exchange_rate_cierre' => '36.5000',
        ], $overrides);
    }

    public function test_rango_sin_cierres_devuelve_ceros_y_ventana_vacia(): void
    {
        $reporte = RollupCierres::agregar([]);

        $this->assertNull($reporte['ventana_cubierta']['desde']);
        $this->assertNull($reporte['ventana_cubierta']['hasta']);
        $this->assertSame(0, $reporte['ventana_cubierta']['cierres_incluidos']);
        $this->assertSame(0.0, $reporte['total_ventas_bs']);
        $this->assertSame(0.0, $reporte['total_efectivo_bs']);
        $this->assertNull($reporte['arqueo_efectivo_bs']);
        $this->assertNull($reporte['faltante_sobrante_bs']);
        $this->assertSame([], $reporte['cierres']);
    }

    public function test_rango_vacio_conserva_el_shape_de_cuatro_metodos(): void
    {
        $reporte = RollupCierres::agregar([]);

        $this->assertSame(
            ['efectivo', 'transferencia', 'pago_movil', 'punto_venta'],
            array_keys($reporte['desglose_metodos']['bs']),
        );
        $this->assertSame(0, $reporte['desglose_metodos']['bs']['efectivo']['ventas']);
        $this->assertSame(0.0, $reporte['desglose_metodos']['bs']['efectivo']['efectivo']);
    }

    public function test_suma_las_filas_del_rango(): void
    {
        $reporte = RollupCierres::agregar([
            $this->fila(['id' => 1, 'total_ventas_bs' => '100.00', 'total_efectivo_bs' => '100.00']),
            $this->fila(['id' => 2, 'total_ventas_bs' => '50.50', 'total_efectivo_bs' => '40.25']),
        ]);

        $this->assertSame(150.5, $reporte['total_ventas_bs']);
        $this->assertSame(140.25, $reporte['total_efectivo_bs']);
        $this->assertSame(2, $reporte['ventana_cubierta']['cierres_incluidos']);
        $this->assertCount(2, $reporte['cierres']);
    }

    public function test_ventana_cubierta_expone_el_minimo_y_el_maximo_de_fecha_fin(): void
    {
        $reporte = RollupCierres::agregar([
            $this->fila(['id' => 1, 'fecha_fin' => new DateTimeImmutable('2026-08-12 12:00:00')]),
            $this->fila(['id' => 2, 'fecha_fin' => new DateTimeImmutable('2026-08-13 23:59:59')]),
            $this->fila(['id' => 3, 'fecha_fin' => new DateTimeImmutable('2026-08-13 09:00:00')]),
        ]);

        $this->assertSame(
            '2026-08-12 12:00:00',
            $reporte['ventana_cubierta']['desde']->format('Y-m-d H:i:s'),
        );
        $this->assertSame(
            '2026-08-13 23:59:59',
            $reporte['ventana_cubierta']['hasta']->format('Y-m-d H:i:s'),
        );
    }

    public function test_arqueo_y_faltante_quedan_nulos_si_ninguna_fila_los_trae(): void
    {
        $reporte = RollupCierres::agregar([$this->fila()]);

        $this->assertNull($reporte['arqueo_efectivo_bs']);
        $this->assertNull($reporte['arqueo_efectivo_usd']);
        $this->assertNull($reporte['faltante_sobrante_bs']);
        $this->assertNull($reporte['faltante_sobrante_usd']);
    }

    public function test_arqueo_y_faltante_suman_solo_las_filas_que_los_traen(): void
    {
        $reporte = RollupCierres::agregar([
            $this->fila(['id' => 1, 'arqueo_efectivo_bs' => '90.00', 'faltante_sobrante_bs' => '-10.00']),
            $this->fila(['id' => 2]),
            $this->fila(['id' => 3, 'arqueo_efectivo_bs' => '25.50', 'faltante_sobrante_bs' => '5.50']),
        ]);

        $this->assertSame(115.5, $reporte['arqueo_efectivo_bs']);
        $this->assertSame(-4.5, $reporte['faltante_sobrante_bs']);
    }

    public function test_desglose_se_fusiona_por_metodo_y_moneda(): void
    {
        $reporte = RollupCierres::agregar([
            $this->fila([
                'id' => 1,
                'desglose_metodos' => [
                    'bs' => ['efectivo' => ['ventas' => 100, 'egresos' => 10, 'efectivo' => 90]],
                    'usd' => ['efectivo' => ['ventas' => 5, 'egresos' => 0, 'efectivo' => 5]],
                ],
            ]),
            $this->fila([
                'id' => 2,
                'desglose_metodos' => [
                    'bs' => ['efectivo' => ['ventas' => 50, 'egresos' => 0, 'efectivo' => 50]],
                    'usd' => ['efectivo' => ['ventas' => 2, 'egresos' => 1, 'efectivo' => 1]],
                ],
            ]),
        ]);

        $this->assertSame(150.0, $reporte['desglose_metodos']['bs']['efectivo']['ventas']);
        $this->assertSame(10.0, $reporte['desglose_metodos']['bs']['efectivo']['egresos']);
        $this->assertSame(140.0, $reporte['desglose_metodos']['bs']['efectivo']['efectivo']);
        $this->assertSame(7.0, $reporte['desglose_metodos']['usd']['efectivo']['ventas']);
        $this->assertSame(0.0, $reporte['desglose_metodos']['bs']['pago_movil']['ventas']);
    }

    public function test_cierres_expone_el_shape_completo_sin_convertir_los_valores(): void
    {
        $reporte = RollupCierres::agregar([$this->fila(['total_ventas_bs' => '100.00'])]);

        $cierre = $reporte['cierres'][0];

        $this->assertSame([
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
        ], array_keys($cierre));

        $this->assertSame('100.00', $cierre['total_ventas_bs']);
        $this->assertSame('36.5000', $cierre['exchange_rate_cierre']);
    }

    public function test_fila_con_desglose_nulo_no_rompe_la_fusion(): void
    {
        $reporte = RollupCierres::agregar([
            $this->fila(['id' => 1, 'desglose_metodos' => null]),
            $this->fila([
                'id' => 2,
                'desglose_metodos' => [
                    'bs' => ['efectivo' => ['ventas' => 30, 'egresos' => 0, 'efectivo' => 30]],
                ],
            ]),
        ]);

        $this->assertSame(30.0, $reporte['desglose_metodos']['bs']['efectivo']['ventas']);
    }
}
