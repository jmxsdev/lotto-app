<?php

namespace Lotto\Kernel\Tests\Configuracion;

use Lotto\Kernel\Configuracion\Domain\ConfiguracionNodo;
use Lotto\Kernel\Configuracion\Domain\OrigenConfiguracion;
use Lotto\Kernel\Configuracion\Domain\ParametroConfiguracion;
use Lotto\Kernel\Configuracion\Domain\ResolutorConfiguracion;
use Lotto\Kernel\Identidad\Domain\Nivel;
use PHPUnit\Framework\TestCase;

final class ResolutorConfiguracionTest extends TestCase
{
    private ResolutorConfiguracion $resolutor;

    protected function setUp(): void
    {
        $this->resolutor = new ResolutorConfiguracion;
    }

    public function test_default_de_monedas(): void
    {
        $valor = $this->resolutor->resolver([], ParametroConfiguracion::MonedasPermitidas);

        $this->assertSame(['bs' => true, 'usd' => true], $valor->valor);
        $this->assertSame(OrigenConfiguracion::Default, $valor->origen);
        $this->assertNull($valor->limitePadre);
    }

    public function test_valor_propio_y_heredado(): void
    {
        $cadena = [
            $this->nodo(Nivel::Master, [
                ParametroConfiguracion::MonedasPermitidas->value => ['bs' => true, 'usd' => false],
            ]),
            $this->nodo(Nivel::Banca, [
                ParametroConfiguracion::MonedasPermitidas->value => ['bs' => true, 'usd' => false],
            ]),
            $this->nodo(Nivel::Grupo),
        ];

        $valor = $this->resolutor->resolver($cadena, ParametroConfiguracion::MonedasPermitidas);

        $this->assertSame(['bs' => true, 'usd' => false], $valor->valor);
        $this->assertSame(OrigenConfiguracion::Heredado, $valor->origen);
        $this->assertSame(['bs' => true, 'usd' => false], $valor->limitePadre);

        $cadena[2] = $this->nodo(Nivel::Grupo, [
            ParametroConfiguracion::MonedasPermitidas->value => ['bs' => true, 'usd' => false],
        ]);

        $propio = $this->resolutor->resolver($cadena, ParametroConfiguracion::MonedasPermitidas);

        $this->assertSame(OrigenConfiguracion::Propio, $propio->origen);
        $this->assertSame(['bs' => true, 'usd' => false], $propio->limitePadre);
    }

    public function test_subset_valido_e_invalido(): void
    {
        $padre = $this->nodo(Nivel::Master, [
            ParametroConfiguracion::MonedasPermitidas->value => ['bs' => true, 'usd' => false],
        ]);

        $hijo = $this->nodo(Nivel::Banca);

        $this->assertTrue(
            $this->resolutor->validarOverride(
                [$padre, $hijo],
                ParametroConfiguracion::MonedasPermitidas,
                ['bs' => true, 'usd' => false],
            )->esPermitido(),
        );

        $invalido = $this->resolutor->validarOverride(
            [$padre, $hijo],
            ParametroConfiguracion::MonedasPermitidas,
            ['bs' => true, 'usd' => true],
        );

        $this->assertFalse($invalido->esPermitido());
        $this->assertArrayHasKey('valor', $invalido->errores);
    }

    public function test_techo_de_vigencia(): void
    {
        $padre = $this->nodo(Nivel::Master, [
            ParametroConfiguracion::VigenciaPremios->value => 30,
        ]);

        $hijo = $this->nodo(Nivel::Banca);

        $this->assertTrue(
            $this->resolutor->validarOverride(
                [$padre, $hijo],
                ParametroConfiguracion::VigenciaPremios,
                20,
            )->esPermitido(),
        );

        $this->assertFalse(
            $this->resolutor->validarOverride(
                [$padre, $hijo],
                ParametroConfiguracion::VigenciaPremios,
                31,
            )->esPermitido(),
        );
    }

    public function test_techo_sin_padre_permite(): void
    {
        $this->assertTrue(
            $this->resolutor->validarOverride(
                [],
                ParametroConfiguracion::TiempoEliminacion,
                120,
            )->esPermitido(),
        );
    }

    public function test_piso_de_limite_minimo(): void
    {
        $padre = $this->nodo(Nivel::Banca, [
            ParametroConfiguracion::LimiteMinimo->value => 10,
        ]);

        $hijo = $this->nodo(Nivel::Grupo);

        $this->assertTrue(
            $this->resolutor->validarOverride(
                [$padre, $hijo],
                ParametroConfiguracion::LimiteMinimo,
                15,
            )->esPermitido(),
        );

        $this->assertFalse(
            $this->resolutor->validarOverride(
                [$padre, $hijo],
                ParametroConfiguracion::LimiteMinimo,
                9,
            )->esPermitido(),
        );
    }

    public function test_max_ventas_global_es_techo_del_padre(): void
    {
        $padre = $this->nodo(Nivel::Master, [
            ParametroConfiguracion::MaxVentasTotales->value => 90,
        ]);

        $hijo = $this->nodo(Nivel::Banca);

        $this->assertTrue(
            $this->resolutor->validarOverride(
                [$padre, $hijo],
                ParametroConfiguracion::MaxVentasTotales,
                80,
            )->esPermitido(),
        );

        $this->assertFalse(
            $this->resolutor->validarOverride(
                [$padre, $hijo],
                ParametroConfiguracion::MaxVentasTotales,
                100,
            )->esPermitido(),
        );
    }

    /**
     * @param  array<string, mixed>  $valores
     */
    private function nodo(Nivel $nivel, array $valores = []): ConfiguracionNodo
    {
        return new ConfiguracionNodo($nivel, $valores);
    }
}
