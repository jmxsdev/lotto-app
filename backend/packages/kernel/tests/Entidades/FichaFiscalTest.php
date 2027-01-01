<?php

namespace Lotto\Kernel\Tests\Entidades;

use Lotto\Kernel\Entidades\Domain\FichaFiscal;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class FichaFiscalTest extends TestCase
{
    public function test_desde_acepta_snake_case_y_camel_case(): void
    {
        $snake = FichaFiscal::desde([
            'rif' => 'J-30468971-3',
            'razon_social' => 'Banca Ejemplo',
            'direccion_fiscal' => 'Av. Principal',
            'pais' => 'VE',
            'regimen_fiscal' => 'ordinario',
        ]);

        $this->assertSame('J-30468971-3', $snake->rif);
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

    public function test_desde_limpia_direccion_fiscal_pais_y_regimen_fiscal(): void
    {
        $ficha = FichaFiscal::desde([
            'direccion_fiscal' => "  Av. Fiscal 10 \t",
            'pais' => ' VE ',
            'regimen_fiscal' => ' ordinario ',
        ]);

        $this->assertSame('Av. Fiscal 10', $ficha->direccionFiscal);
        $this->assertSame('VE', $ficha->pais);
        $this->assertSame('ordinario', $ficha->regimenFiscal);
    }

    public function test_desde_convierte_campos_vacios_en_nulos(): void
    {
        $ficha = FichaFiscal::desde([
            'direccion_fiscal' => '   ',
            'pais' => null,
            'regimen_fiscal' => "\t\n",
        ]);

        $this->assertNull($ficha->direccionFiscal);
        $this->assertNull($ficha->pais);
        $this->assertNull($ficha->regimenFiscal);
    }

    public function test_desde_rechaza_claves_desconocidas(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Campo desconocido en la ficha fiscal: regimen');

        FichaFiscal::desde([
            'rif' => 'J-30468971-3',
            'regimen' => 'ordinario',
        ]);
    }

    #[DataProvider('valoresNoString')]
    public function test_desde_rechaza_valores_no_string(string $campo, mixed $valor): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("El campo {$campo} de la ficha fiscal debe ser texto o nulo.");

        FichaFiscal::desde([$campo => $valor]);
    }

    /**
     * @return array<string, array{string, mixed}>
     */
    public static function valoresNoString(): array
    {
        return [
            'rif como arreglo' => ['rif', ['J-30468971-3']],
            'pais como entero' => ['pais', 123],
            'regimen como booleano' => ['regimen_fiscal', true],
            'razon social como flotante' => ['razon_social', 3.14],
            'direccion fiscal camel como objeto' => ['direccionFiscal', new \stdClass],
        ];
    }

    public function test_a_array_usa_snake_case(): void
    {
        $ficha = new FichaFiscal(
            rif: 'V-12345678-1',
            razonSocial: 'Banca',
            direccionFiscal: 'Av. 1',
            pais: 'VE',
            regimenFiscal: null,
        );

        $this->assertSame([
            'rif' => 'V-12345678-1',
            'razon_social' => 'Banca',
            'direccion_fiscal' => 'Av. 1',
            'pais' => 'VE',
            'regimen_fiscal' => null,
        ], $ficha->aArray());
    }
}
