<?php

namespace Lotto\Kernel\Tests\Identidad;

use Lotto\Kernel\Identidad\Domain\Excepcion\RolInmutable;
use PHPUnit\Framework\TestCase;

final class RolInmutableTest extends TestCase
{
    public function test_expone_el_mensaje_de_dominio(): void
    {
        $excepcion = new RolInmutable(['taquilla'], 'master');

        $this->assertSame(
            'El rol de un usuario no puede cambiarse una vez asignado.',
            $excepcion->getMessage(),
        );
    }

    public function test_expone_el_set_actual_y_el_rol_solicitado(): void
    {
        $excepcion = new RolInmutable(['agencia', 'taquilla'], 'taquilla');

        $this->assertSame(['agencia', 'taquilla'], $excepcion->rolesActuales());
        $this->assertSame('taquilla', $excepcion->rolSolicitado());
    }
}
