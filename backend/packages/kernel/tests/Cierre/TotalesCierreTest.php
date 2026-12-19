<?php

namespace Lotto\Kernel\Tests\Cierre;

use Lotto\Kernel\Cierre\Domain\DesgloseMetodos;
use Lotto\Kernel\Cierre\Domain\TotalesCierre;
use PHPUnit\Framework\TestCase;

final class TotalesCierreTest extends TestCase
{
    public function test_totales_son_ventas_menos_egresos_redondeados_a_dos_decimales(): void
    {
        $totales = TotalesCierre::calcular(
            ventasBs: 150.006,
            ventasUsd: 15.004,
            ventasEquivalente: 697.5,
            egresosBs: 40.0,
            egresosUsd: 3.0,
            desgloseMetodos: DesgloseMetodos::armar([], []),
        );

        $this->assertSame(150.01, $totales['total_ventas_bs']);
        $this->assertSame(15.0, $totales['total_ventas_usd']);
        $this->assertSame(697.5, $totales['total_ventas_bs_equivalent']);
        $this->assertSame(40.0, $totales['total_egresos_bs']);
        $this->assertSame(3.0, $totales['total_egresos_usd']);
        $this->assertSame(110.01, $totales['total_efectivo_bs']);
        $this->assertSame(12.0, $totales['total_efectivo_usd']);
    }

    public function test_comision_queda_en_cero(): void
    {
        $totales = TotalesCierre::calcular(100.0, 0.0, 100.0, 0.0, 0.0, DesgloseMetodos::armar([], []));

        $this->assertSame(0.0, $totales['comision_bs_equivalent']);
    }

    public function test_periodo_sin_movimientos_devuelve_ceros(): void
    {
        $totales = TotalesCierre::calcular(0.0, 0.0, 0.0, 0.0, 0.0, DesgloseMetodos::armar([], []));

        $this->assertSame(0.0, $totales['total_ventas_bs']);
        $this->assertSame(0.0, $totales['total_efectivo_bs']);
        $this->assertSame(0.0, $totales['total_efectivo_usd']);
    }

    public function test_desglose_recibido_se_devuelve_sin_alterar(): void
    {
        $desglose = DesgloseMetodos::armar(
            [['metodo_pago' => 'efectivo', 'bs' => 10, 'usd' => 0]],
            [],
        );

        $totales = TotalesCierre::calcular(10.0, 0.0, 10.0, 0.0, 0.0, $desglose);

        $this->assertSame($desglose, $totales['desglose_metodos']);
    }

    public function test_egresos_mayores_que_ventas_dan_efectivo_negativo(): void
    {
        $totales = TotalesCierre::calcular(10.0, 0.0, 10.0, 25.0, 0.0, DesgloseMetodos::armar([], []));

        $this->assertSame(-15.0, $totales['total_efectivo_bs']);
    }
}
