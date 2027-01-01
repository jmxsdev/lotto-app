<?php

namespace Lotto\Kernel\Tests\Configuracion;

use Lotto\Kernel\Configuracion\Domain\ConfiguracionNodo;
use Lotto\Kernel\Configuracion\Domain\ParametroConfiguracion;
use Lotto\Kernel\Configuracion\Domain\ResolutorConfiguracion;
use Lotto\Kernel\Identidad\Domain\Nivel;
use PHPUnit\Framework\TestCase;

/**
 * F3b S3 — restricciones de valor en la validación de overrides.
 */
final class OverrideRestriccionesTest extends TestCase
{
    private ResolutorConfiguracion $resolutor;

    protected function setUp(): void
    {
        $this->resolutor = new ResolutorConfiguracion;
    }

    public function test_vigencia_negativa_es_denegada(): void
    {
        $resultado = $this->resolutor->validarOverride(
            [],
            ParametroConfiguracion::VigenciaPremios,
            -5,
        );

        $this->assertFalse($resultado->esPermitido());
        $this->assertArrayHasKey('valor', $resultado->errores);
    }

    public function test_vigencia_cero_es_denegada(): void
    {
        $resultado = $this->resolutor->validarOverride(
            [],
            ParametroConfiguracion::VigenciaPremios,
            0,
        );

        $this->assertFalse($resultado->esPermitido());
    }

    public function test_vigencia_decimal_es_denegada(): void
    {
        $resultado = $this->resolutor->validarOverride(
            [],
            ParametroConfiguracion::VigenciaPremios,
            10.5,
        );

        $this->assertFalse($resultado->esPermitido());
    }

    public function test_vigencia_no_numerica_es_denegada(): void
    {
        $resultado = $this->resolutor->validarOverride(
            [],
            ParametroConfiguracion::VigenciaPremios,
            'veinte',
        );

        $this->assertFalse($resultado->esPermitido());
    }

    public function test_tiempo_cero_es_denegado(): void
    {
        $resultado = $this->resolutor->validarOverride(
            [],
            ParametroConfiguracion::TiempoEliminacion,
            0,
        );

        $this->assertFalse($resultado->esPermitido());
    }

    public function test_tiempo_sobre_120_es_denegado(): void
    {
        $resultado = $this->resolutor->validarOverride(
            [],
            ParametroConfiguracion::TiempoEliminacion,
            121,
        );

        $this->assertFalse($resultado->esPermitido());
    }

    public function test_tiempo_120_es_permitido(): void
    {
        $resultado = $this->resolutor->validarOverride(
            [],
            ParametroConfiguracion::TiempoEliminacion,
            120,
        );

        $this->assertTrue($resultado->esPermitido());
    }

    public function test_moneda_fuera_del_subset_bs_usd_es_denegada(): void
    {
        $padre = $this->nodo(Nivel::SuperMaster, [
            ParametroConfiguracion::MonedasPermitidas->value => ['bs' => true, 'usd' => true],
        ]);

        $resultado = $this->resolutor->validarOverride(
            [$padre, $this->nodo(Nivel::Master)],
            ParametroConfiguracion::MonedasPermitidas,
            ['bs' => true, 'eur' => true],
        );

        $this->assertFalse($resultado->esPermitido());
    }

    public function test_moneda_con_valor_no_booleano_es_denegada(): void
    {
        $padre = $this->nodo(Nivel::SuperMaster, [
            ParametroConfiguracion::MonedasPermitidas->value => ['bs' => true, 'usd' => true],
        ]);

        $resultado = $this->resolutor->validarOverride(
            [$padre, $this->nodo(Nivel::Master)],
            ParametroConfiguracion::MonedasPermitidas,
            ['bs' => true, 'usd' => 'yes'],
        );

        $this->assertFalse($resultado->esPermitido());
    }

    /**
     * @param  array<string, mixed>  $valores
     */
    private function nodo(Nivel $nivel, array $valores = []): ConfiguracionNodo
    {
        return new ConfiguracionNodo($nivel, $valores);
    }
}
