<?php

namespace Lotto\Kernel\Tests\Entidades;

use Lotto\Kernel\Entidades\Domain\PerfilEntidad;
use PHPUnit\Framework\TestCase;

final class PerfilEntidadTest extends TestCase
{
    public function test_desde_compone_contacto_y_fiscal(): void
    {
        $perfil = PerfilEntidad::desde([
            'nombre' => ' Banca Ejemplo ',
            'codigo' => ' BT001 ',
            'contacto' => [
                'email' => 'banca@example.com',
                'telefono' => '0414-1234567',
            ],
            'fiscal' => [
                'rif' => 'J-30468971-3',
                'razon_social' => 'Banca Ejemplo, C.A.',
                'direccion_fiscal' => 'Av. Fiscal, Torre 2',
                'pais' => 'VE',
                'regimen_fiscal' => 'ordinario',
            ],
        ]);

        $this->assertSame('Banca Ejemplo', $perfil->nombre);
        $this->assertSame('BT001', $perfil->codigo);
        $this->assertSame('banca@example.com', $perfil->contacto->email);
        $this->assertSame('J-30468971-3', $perfil->fiscal->rif);
        $this->assertSame('Banca Ejemplo, C.A.', $perfil->fiscal->razonSocial);
        $this->assertSame('Av. Fiscal, Torre 2', $perfil->fiscal->direccionFiscal);
        $this->assertSame('VE', $perfil->fiscal->pais);
        $this->assertSame('ordinario', $perfil->fiscal->regimenFiscal);
    }

    public function test_desde_rechaza_campos_fiscales_desconocidos(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Campo desconocido en la ficha fiscal: regimen');

        PerfilEntidad::desde([
            'nombre' => 'Banca',
            'codigo' => 'BT001',
            'contacto' => [],
            'fiscal' => ['regimen' => 'ordinario'],
        ]);
    }

    public function test_a_array_anida_contacto_y_fiscal(): void
    {
        $perfil = PerfilEntidad::desde([
            'nombre' => 'Banca',
            'codigo' => 'BT001',
            'contacto' => ['email' => 'banca@example.com'],
            'fiscal' => ['rif' => 'J-30468971-3'],
        ]);

        $this->assertSame([
            'nombre' => 'Banca',
            'codigo' => 'BT001',
            'contacto' => [
                'email' => 'banca@example.com',
                'telefono' => null,
                'direccion' => null,
                'estado' => null,
                'municipio' => null,
            ],
            'fiscal' => [
                'rif' => 'J-30468971-3',
                'razon_social' => null,
                'direccion_fiscal' => null,
                'pais' => null,
                'regimen_fiscal' => null,
            ],
        ], $perfil->aArray());
    }
}
