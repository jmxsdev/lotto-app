<?php

namespace Lotto\Kernel\Tests\Cierre;

use Lotto\Kernel\Cierre\Domain\DesgloseMetodos;
use PHPUnit\Framework\TestCase;

final class DesgloseMetodosTest extends TestCase
{
    public function test_shape_vacio_trae_los_cuatro_metodos_por_moneda_en_cero(): void
    {
        $desglose = DesgloseMetodos::armar([], []);

        $this->assertSame(['bs', 'usd'], array_keys($desglose));

        foreach (['bs', 'usd'] as $moneda) {
            $this->assertSame(
                ['efectivo', 'transferencia', 'pago_movil', 'punto_venta'],
                array_keys($desglose[$moneda]),
            );

            foreach ($desglose[$moneda] as $metodo) {
                $this->assertSame(['ventas', 'egresos', 'efectivo'], array_keys($metodo));
            }
        }

        $this->assertSame(0, $desglose['bs']['efectivo']['ventas']);
        $this->assertSame(0, $desglose['bs']['efectivo']['egresos']);
        $this->assertSame(0.0, $desglose['bs']['efectivo']['efectivo']);
    }

    public function test_ventas_y_egresos_se_acumulan_por_metodo_en_bolivares(): void
    {
        $desglose = DesgloseMetodos::armar(
            [
                ['metodo_pago' => 'efectivo', 'bs' => 100, 'usd' => 0],
                ['metodo_pago' => 'pago_movil', 'bs' => 50, 'usd' => 0],
                ['metodo_pago' => 'efectivo', 'bs' => 25, 'usd' => 0],
            ],
            [
                ['metodo_pago' => 'efectivo', 'bs' => 30, 'usd' => 0],
            ],
        );

        $this->assertSame(125.0, $desglose['bs']['efectivo']['ventas']);
        $this->assertSame(30.0, $desglose['bs']['efectivo']['egresos']);
        $this->assertSame(95.0, $desglose['bs']['efectivo']['efectivo']);
        $this->assertSame(50.0, $desglose['bs']['pago_movil']['ventas']);
        $this->assertSame(50.0, $desglose['bs']['pago_movil']['efectivo']);
    }

    public function test_usd_cae_integro_en_efectivo_aunque_el_pago_use_otro_metodo(): void
    {
        $desglose = DesgloseMetodos::armar(
            [['metodo_pago' => 'transferencia', 'bs' => 10, 'usd' => 5]],
            [['metodo_pago' => 'punto_venta', 'bs' => 4, 'usd' => 2]],
        );

        $this->assertSame(5.0, $desglose['usd']['efectivo']['ventas']);
        $this->assertSame(2.0, $desglose['usd']['efectivo']['egresos']);
        $this->assertSame(3.0, $desglose['usd']['efectivo']['efectivo']);
        $this->assertSame(0, $desglose['usd']['transferencia']['ventas']);
        $this->assertSame(10.0, $desglose['bs']['transferencia']['ventas']);
    }

    public function test_pago_sin_metodo_se_contabiliza_como_efectivo(): void
    {
        $desglose = DesgloseMetodos::armar(
            [['metodo_pago' => null, 'bs' => 40, 'usd' => 0]],
            [],
        );

        $this->assertSame(40.0, $desglose['bs']['efectivo']['ventas']);
    }

    public function test_metodo_fuera_del_catalogo_no_pierde_el_monto(): void
    {
        $desglose = DesgloseMetodos::armar(
            [['metodo_pago' => 'billetera_movil', 'bs' => 70, 'usd' => 0]],
            [],
        );

        $this->assertSame(70.0, $desglose['bs']['billetera_movil']['ventas']);
        $this->assertSame(70.0, $desglose['bs']['billetera_movil']['efectivo']);
    }

    public function test_efectivo_se_redondea_a_dos_decimales(): void
    {
        $desglose = DesgloseMetodos::armar(
            [['metodo_pago' => 'efectivo', 'bs' => 10.005, 'usd' => 0]],
            [['metodo_pago' => 'efectivo', 'bs' => 0.004, 'usd' => 0]],
        );

        $this->assertSame(10.0, $desglose['bs']['efectivo']['efectivo']);
    }
}
