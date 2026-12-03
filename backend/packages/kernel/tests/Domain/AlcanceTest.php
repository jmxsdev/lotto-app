<?php

namespace Lotto\Kernel\Tests\Domain;

use Lotto\Kernel\Identidad\Domain\Nivel;
use Lotto\Kernel\Identidad\Domain\Rol;
use Lotto\Kernel\Jerarquia\Domain\Actor;
use Lotto\Kernel\Jerarquia\Domain\Alcance;
use Lotto\Kernel\Jerarquia\Domain\NodoId;
use PHPUnit\Framework\TestCase;

final class AlcanceTest extends TestCase
{
    public function test_global_incluye_cualquier_raiz(): void
    {
        $alcance = Alcance::para(Actor::sistema(1));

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

    public function test_subarbol_acepta_raiz_efectiva_de_cualquier_nivel(): void
    {
        $raiz = new NodoId(Nivel::Banca, 1);
        $alcance = Alcance::subarbol($raiz);

        $this->assertTrue($alcance->esSubarbol());
        $this->assertSame([$raiz], $alcance->raices());
    }

    public function test_para_actor_de_sistema_es_global(): void
    {
        $this->assertTrue(Alcance::para(Actor::sistema(1))->esGlobal());
    }

    public function test_para_actor_de_negocio_usa_sus_raices(): void
    {
        $raiz = new NodoId(Nivel::Master, 1);
        $actor = Actor::negocio(2, Rol::Master, Nivel::Master, $raiz);
        $alcance = Alcance::para($actor);

        $this->assertTrue($alcance->esSubarbol());
        $this->assertSame([$raiz], $alcance->raices());
    }

    public function test_para_actor_de_negocio_sin_raices_es_vacio(): void
    {
        $actor = Actor::negocio(2, Rol::Master, Nivel::Master);

        $this->assertTrue(Alcance::para($actor)->esVacio());
    }
}
