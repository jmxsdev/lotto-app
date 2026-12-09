<?php

namespace Lotto\Kernel\Tests\Configuracion;

use Lotto\Kernel\Configuracion\Domain\CascadaConfiguracion;
use Lotto\Kernel\Configuracion\Domain\ParametroConfiguracion;
use PHPUnit\Framework\TestCase;

final class CascadaConfiguracionTest extends TestCase
{
    private CascadaConfiguracion $cascada;

    protected function setUp(): void
    {
        $this->cascada = new CascadaConfiguracion;
    }

    public function test_techo_recorta_hijos_por_encima(): void
    {
        $ajustes = $this->cascada->ajustar(
            ParametroConfiguracion::MaxVentasTotales,
            85,
            [90, 80, null],
        );

        $this->assertSame(85, $ajustes[0]->valor);
        $this->assertTrue($ajustes[0]->ajustado);
        $this->assertSame(80, $ajustes[1]->valor);
        $this->assertFalse($ajustes[1]->ajustado);
        $this->assertNull($ajustes[2]->valor);
        $this->assertFalse($ajustes[2]->ajustado);
    }

    public function test_piso_eleva_hijos_por_debajo(): void
    {
        $ajustes = $this->cascada->ajustar(
            ParametroConfiguracion::LimiteMinimo,
            20,
            [15, 25],
        );

        $this->assertSame(20, $ajustes[0]->valor);
        $this->assertTrue($ajustes[0]->ajustado);
        $this->assertSame(25, $ajustes[1]->valor);
        $this->assertFalse($ajustes[1]->ajustado);
    }

    public function test_subset_recorta_monedas_no_permitidas(): void
    {
        $ajustes = $this->cascada->ajustar(
            ParametroConfiguracion::MonedasPermitidas,
            ['bs' => true, 'usd' => false],
            [['bs' => true, 'usd' => true]],
        );

        $this->assertSame(['bs' => true, 'usd' => false], $ajustes[0]->valor);
        $this->assertTrue($ajustes[0]->ajustado);
    }

    public function test_vigencia_es_techo_en_cascada(): void
    {
        $ajustes = $this->cascada->ajustar(
            ParametroConfiguracion::VigenciaPremios,
            10,
            [20],
        );

        $this->assertSame(10, $ajustes[0]->valor);
        $this->assertTrue($ajustes[0]->ajustado);
    }
}
