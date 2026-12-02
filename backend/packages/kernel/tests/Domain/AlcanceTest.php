<?php

namespace Lotto\Kernel\Tests\Domain;

use Lotto\Kernel\Identidad\Domain\Nivel;
use Lotto\Kernel\Jerarquia\Domain\Alcance;
use Lotto\Kernel\Jerarquia\Domain\NodoId;
use PHPUnit\Framework\TestCase;

final class AlcanceTest extends TestCase
{
    public function test_global_incluye_cualquier_raiz(): void
    {
        $alcance = Alcance::global();

        $this->assertTrue($alcance->esGlobal());
        $this->assertFalse($alcance->esSubarbol());
        $this->assertTrue($alcance->incluyeRaiz(new NodoId(Nivel::SuperMaster, 99)));
    }

    public function test_vacio_no_incluye_raices(): void
    {
        $alcance = Alcance::vacio();

        $this->assertTrue($alcance->esVacio());
        $this->assertFalse($alcance->incluyeRaiz(new NodoId(Nivel::SuperMaster, 1)));
    }

    public function test_subarbol_conserva_raices(): void
    {
        $raiz = new NodoId(Nivel::SuperMaster, 1);
        $otra = new NodoId(Nivel::SuperMaster, 2);
        $alcance = Alcance::subarbol($raiz);

        $this->assertTrue($alcance->esSubarbol());
        $this->assertSame([$raiz], $alcance->raices());
        $this->assertTrue($alcance->incluyeRaiz($raiz));
        $this->assertFalse($alcance->incluyeRaiz($otra));
    }

    public function test_subarbol_sin_raices_es_vacio(): void
    {
        $this->assertTrue(Alcance::subarbol()->esVacio());
    }
}
