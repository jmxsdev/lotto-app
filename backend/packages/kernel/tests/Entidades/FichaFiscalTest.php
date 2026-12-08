<?php

namespace Lotto\Kernel\Tests\Entidades;

use Lotto\Kernel\Entidades\Domain\FichaFiscal;
use PHPUnit\Framework\TestCase;

final class FichaFiscalTest extends TestCase
{
    public function test_desde_acepta_snake_case_y_camel_case(): void
    {
        $snake = FichaFiscal::desde([
            'rif' => 'J-12345678-9',
            'razon_social' => 'Banca Ejemplo',
            'direccion_fiscal' => 'Av. Principal',
            'pais' => 'VE',
            'regimen_fiscal' => 'ordinario',
        ]);

        $this->assertSame('J-12345678-9', $snake->rif);
        $this->assertSame('Banca Ejemplo', $snake->razonSocial);
        $this->assertSame('Av. Principal', $snake->direccionFiscal);
        $this->assertSame('VE', $snake->pais);
        $this->assertSame('ordinario', $snake->regimenFiscal);

        $camel = FichaFiscal::desde([
            'razonSocial' => 'Otra Banca',
            'direccionFiscal' => 'Calle 2',
            'regimenFiscal' => 'especial',
        ]);

        $this->assertSame('Otra Banca', $camel->razonSocial);
        $this->assertSame('Calle 2', $camel->direccionFiscal);
        $this->assertSame('especial', $camel->regimenFiscal);
    }

    public function test_a_array_usa_snake_case(): void
    {
        $ficha = new FichaFiscal(
            rif: 'V-12345678-9',
            razonSocial: 'Banca',
            direccionFiscal: 'Av. 1',
            pais: 'VE',
            regimenFiscal: null,
        );

        $this->assertSame([
            'rif' => 'V-12345678-9',
            'razon_social' => 'Banca',
            'direccion_fiscal' => 'Av. 1',
            'pais' => 'VE',
            'regimen_fiscal' => null,
        ], $ficha->aArray());
    }
}
