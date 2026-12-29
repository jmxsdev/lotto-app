<?php

namespace Lotto\Kernel\Tests\Jerarquia;

use InvalidArgumentException;
use Lotto\Kernel\Identidad\Domain\Nivel;
use Lotto\Kernel\Jerarquia\Domain\EntidadRef;
use PHPUnit\Framework\TestCase;

final class EntidadRefTest extends TestCase
{
    public function test_clave_combina_tipo_e_id(): void
    {
        $ref = new EntidadRef('taquilla', 42);

        $this->assertSame('taquilla:42', $ref->clave());
    }

    public function test_igualdad_compara_tipo_e_id(): void
    {
        $una = new EntidadRef('grupo', 3);

        $this->assertTrue($una->igualA(new EntidadRef('grupo', 3)));
        $this->assertFalse($una->igualA(new EntidadRef('grupo', 4)));
        $this->assertFalse($una->igualA(new EntidadRef('banca', 3)));
    }

    public function test_nivel_deriva_del_tipo(): void
    {
        $this->assertSame(Nivel::Taquilla, (new EntidadRef('taquilla', 1))->nivel());
        $this->assertSame(Nivel::SuperMaster, (new EntidadRef('super_master', 1))->nivel());
        $this->assertNull((new EntidadRef('local', 1))->nivel());
    }

    public function test_tipo_vacio_o_id_no_positivo_es_invalido(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new EntidadRef('  ', 1);
    }

    public function test_id_cero_es_invalido(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new EntidadRef('banca', 0);
    }
}
