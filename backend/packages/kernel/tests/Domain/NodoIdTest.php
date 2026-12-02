<?php

namespace Lotto\Kernel\Tests\Domain;

use Lotto\Kernel\Identidad\Domain\Nivel;
use Lotto\Kernel\Jerarquia\Domain\NodoId;
use PHPUnit\Framework\TestCase;

final class NodoIdTest extends TestCase
{
    public function test_identifica_nivel_e_id(): void
    {
        $nodo = new NodoId(Nivel::Banca, 7);

        $this->assertSame(Nivel::Banca, $nodo->nivel);
        $this->assertSame(7, $nodo->id);
        $this->assertSame('banca:7', (string) $nodo);
    }

    public function test_compara_por_nivel_e_id(): void
    {
        $a = new NodoId(Nivel::Banca, 7);
        $b = new NodoId(Nivel::Banca, 7);
        $c = new NodoId(Nivel::Grupo, 7);

        $this->assertTrue($a->es($b));
        $this->assertFalse($a->es($c));
    }

    public function test_rechaza_id_no_positivo(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new NodoId(Nivel::Banca, 0);
    }
}
