<?php

namespace Lotto\Kernel\Tests\Domain;

use Lotto\Kernel\Identidad\Domain\Nivel;
use Lotto\Kernel\Jerarquia\Domain\NodoId;
use Lotto\Kernel\Jerarquia\Domain\NodoJerarquico;
use PHPUnit\Framework\TestCase;

final class NodoJerarquicoTest extends TestCase
{
    public function test_raiz_sin_padre(): void
    {
        $nodo = new NodoJerarquico(new NodoId(Nivel::SuperMaster, 1));

        $this->assertTrue($nodo->esRaiz());
        $this->assertTrue($nodo->esActivo());
    }

    public function test_hijo_con_padre(): void
    {
        $raiz = new NodoId(Nivel::SuperMaster, 1);
        $nodo = new NodoJerarquico(new NodoId(Nivel::Master, 2), $raiz, false);

        $this->assertFalse($nodo->esRaiz());
        $this->assertFalse($nodo->esActivo());
        $this->assertTrue($nodo->padre?->es($raiz) ?? false);
    }
}
