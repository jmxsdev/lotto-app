<?php

namespace Lotto\Kernel\Tests\Entidades;

use Lotto\Kernel\Entidades\Domain\FichaContacto;
use PHPUnit\Framework\TestCase;

final class FichaContactoTest extends TestCase
{
    public function test_desde_normaliza_textos_y_vacios(): void
    {
        $ficha = FichaContacto::desde([
            'email' => '  banca@example.com ',
            'telefono' => ' 0414-1234567 ',
            'direccion' => '  ',
            'estado' => ' Zulia ',
            'municipio' => null,
        ]);

        $this->assertSame('banca@example.com', $ficha->email);
        $this->assertSame('0414-1234567', $ficha->telefono);
        $this->assertNull($ficha->direccion);
        $this->assertSame('Zulia', $ficha->estado);
        $this->assertNull($ficha->municipio);
    }

    public function test_valores_por_defecto_son_null(): void
    {
        $ficha = new FichaContacto;

        $this->assertSame([
            'email' => null,
            'telefono' => null,
            'direccion' => null,
            'estado' => null,
            'municipio' => null,
        ], $ficha->aArray());
    }
}
