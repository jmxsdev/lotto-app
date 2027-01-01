<?php

namespace Lotto\Kernel\Tests\Entidades;

use Lotto\Kernel\Entidades\Domain\RifVenezolano;
use PHPUnit\Framework\TestCase;

final class RifVenezolanoTest extends TestCase
{
    public function test_rif_con_digito_verificador_valido_es_aceptado(): void
    {
        foreach ([
            'J-30468971-3',
            'G-20009048-0',
            'J-10000009-0',
            'J-10000004-0',
            'V-12345678-1',
            'E-12345678-8',
            'J-12345678-4',
            'C-12345678-4',
            'P-12345678-0',
        ] as $rif) {
            $this->assertTrue(RifVenezolano::esValido($rif), "RIF inválido: {$rif}");
        }
    }

    public function test_rif_sin_guiones_o_en_minusculas_es_aceptado(): void
    {
        $this->assertTrue(RifVenezolano::esValido('J304689713'));
        $this->assertTrue(RifVenezolano::esValido('j-30468971-3'));
    }

    public function test_rif_con_digito_verificador_incorrecto_se_rechaza(): void
    {
        foreach (['J-30468971-4', 'J-12345678-9', 'V-12345678-9'] as $rif) {
            $this->assertFalse(RifVenezolano::esValido($rif), "RIF aceptado con dígito inválido: {$rif}");
        }
    }

    public function test_rif_con_forma_invalida_se_rechaza(): void
    {
        foreach (['123', 'J-3046897-3', 'J-304689710-3', 'J-30468971-A', 'X-30468971-3', 'J-30468971-3-'] as $rif) {
            $this->assertFalse(RifVenezolano::esValido($rif), "RIF con forma inválida aceptado: {$rif}");
        }
    }

    public function test_digito_verificador_convierte_restos_diez_u_once_en_cero(): void
    {
        $this->assertSame(0, RifVenezolano::digitoVerificador('J', '10000009'));
        $this->assertSame(0, RifVenezolano::digitoVerificador('J', '10000004'));
        $this->assertSame(3, RifVenezolano::digitoVerificador('J', '30468971'));
    }
}
