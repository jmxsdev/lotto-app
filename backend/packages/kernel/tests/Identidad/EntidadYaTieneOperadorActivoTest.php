<?php

namespace Lotto\Kernel\Tests\Identidad;

use Lotto\Kernel\Identidad\Domain\Excepcion\EntidadYaTieneOperadorActivo;
use PHPUnit\Framework\TestCase;

final class EntidadYaTieneOperadorActivoTest extends TestCase
{
    public function test_expone_el_mensaje_de_dominio(): void
    {
        $excepcion = new EntidadYaTieneOperadorActivo('banca', 7);

        $this->assertSame(
            'La entidad ya tiene un operador activo.',
            $excepcion->getMessage(),
        );
    }

    public function test_expone_la_entidad_que_ya_tiene_operador_activo(): void
    {
        $excepcion = new EntidadYaTieneOperadorActivo('taquilla', 42);

        $this->assertSame('taquilla', $excepcion->entidadTipo());
        $this->assertSame(42, $excepcion->entidadId());
    }
}
