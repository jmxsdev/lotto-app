<?php

namespace Lotto\Kernel\Tests\Domain;

use Lotto\Kernel\Identidad\Domain\Nivel;
use Lotto\Kernel\Identidad\Domain\Rol;
use Lotto\Kernel\Jerarquia\Domain\Actor;
use Lotto\Kernel\Jerarquia\Domain\CadenaJerarquica;
use Lotto\Kernel\Jerarquia\Domain\NodoId;
use Lotto\Kernel\Jerarquia\Domain\NodoJerarquico;
use Lotto\Kernel\Jerarquia\Domain\PoliticaAlcance;
use Lotto\Kernel\Jerarquia\Domain\Recurso;
use PHPUnit\Framework\TestCase;

final class PoliticaAlcanceTest extends TestCase
{
    private PoliticaAlcance $politica;

    protected function setUp(): void
    {
        $this->politica = new PoliticaAlcance;
    }

    public function test_sistema_tiene_alcance_global_y_puede_todo(): void
    {
        $super = $this->superMaster(1);
        $master = $this->master(10, $super->id);
        $banca = $this->banca(100, $master->id, $super->id);
        $actor = Actor::sistema(1);

        $this->assertTrue($this->politica->visibilidad($actor, new Recurso($banca))->esGlobal());
        $this->assertTrue($this->politica->puedeGestionar($actor, $banca)->esPermitido());
        $this->assertTrue($this->politica->puedeOperar($actor, $banca)->esPermitido());
        $this->assertTrue($this->politica->puedeCrear($actor, Rol::Master, $super)->esPermitido());
    }

    public function test_sistema_puede_crear_super_master_y_master(): void
    {
        $super = $this->superMaster(1);
        $actor = Actor::sistema(1);

        $this->assertTrue($this->politica->puedeCrear($actor, Rol::SuperMaster, $super)->esPermitido());
        $this->assertTrue($this->politica->puedeCrear($actor, Rol::Master, $super)->esPermitido());
    }

    public function test_super_master_puede_crear_master_en_su_arbol(): void
    {
        $super = $this->superMaster(1);
        $actor = Actor::negocio(2, Rol::SuperMaster, Nivel::SuperMaster, $super->id);

        $this->assertTrue($this->politica->puedeCrear($actor, Rol::Master, $super)->esPermitido());
        $this->assertTrue($this->politica->puedeCrear($actor, Rol::SuperMaster, $super)->esDenegado());
    }

    public function test_super_master_solo_ve_su_arbol(): void
    {
        $superA = $this->superMaster(1);
        $superB = $this->superMaster(2);
        $masterA = $this->master(10, $superA->id);
        $masterB = $this->master(20, $superB->id);
        $actor = Actor::negocio(2, Rol::SuperMaster, Nivel::SuperMaster, $superA->id);

        $this->assertTrue($this->politica->visibilidad($actor, new Recurso($masterA))->esSubarbol());
        $this->assertTrue($this->politica->visibilidad($actor, new Recurso($masterB))->esVacio());
        $this->assertTrue($this->politica->puedeGestionar($actor, $masterA)->esPermitido());
        $this->assertTrue($this->politica->puedeGestionar($actor, $masterB)->esDenegado());
    }

    public function test_master_solo_ve_sus_bancas(): void
    {
        $super = $this->superMaster(1);
        $masterA = $this->master(10, $super->id);
        $masterB = $this->master(20, $super->id);
        $bancaA = $this->banca(100, $masterA->id, $super->id);
        $bancaB = $this->banca(200, $masterB->id, $super->id);
        $actor = Actor::negocio(3, Rol::Master, Nivel::Master, $masterA->id);

        $visibilidad = $this->politica->visibilidad($actor, new Recurso($bancaA));

        $this->assertTrue($visibilidad->esSubarbol());
        $this->assertSame([$masterA->id], $visibilidad->raices());
        $this->assertTrue($this->politica->visibilidad($actor, new Recurso($bancaB))->esVacio());
        $this->assertTrue($this->politica->puedeGestionar($actor, $bancaA)->esPermitido());
        $this->assertTrue($this->politica->puedeGestionar($actor, $bancaB)->esDenegado());
        $this->assertTrue($this->politica->puedeOperar($actor, $bancaA)->esPermitido());
        $this->assertTrue($this->politica->puedeOperar($actor, $bancaB)->esDenegado());
    }

    public function test_banca_ve_su_subarbol(): void
    {
        $super = $this->superMaster(1);
        $master = $this->master(10, $super->id);
        $bancaA = $this->banca(100, $master->id, $super->id);
        $bancaB = $this->banca(200, $master->id, $super->id);
        $grupoA = $this->grupo(1000, $bancaA->id, $master->id, $super->id);
        $grupoB = $this->grupo(2000, $bancaB->id, $master->id, $super->id);
        $actor = Actor::negocio(4, Rol::Banca, Nivel::Banca, $bancaA->id);

        $this->assertTrue($this->politica->visibilidad($actor, new Recurso($grupoA))->esSubarbol());
        $this->assertTrue($this->politica->visibilidad($actor, new Recurso($grupoB))->esVacio());
        $this->assertTrue($this->politica->puedeGestionar($actor, $grupoA)->esPermitido());
        $this->assertTrue($this->politica->puedeGestionar($actor, $grupoB)->esDenegado());
    }

    public function test_banca_puede_gestionarse_a_si_misma(): void
    {
        $super = $this->superMaster(1);
        $master = $this->master(10, $super->id);
        $banca = $this->banca(100, $master->id, $super->id);
        $actor = Actor::negocio(4, Rol::Banca, Nivel::Banca, $banca->id);

        $this->assertTrue($this->politica->puedeGestionar($actor, $banca)->esPermitido());
        $this->assertTrue($this->politica->puedeOperar($actor, $banca)->esPermitido());
    }

    public function test_puede_crear_solo_hijos_del_padre_en_alcance(): void
    {
        $super = $this->superMaster(1);
        $master = $this->master(10, $super->id);
        $banca = $this->banca(100, $master->id, $super->id);
        $grupo = $this->grupo(1000, $banca->id, $master->id, $super->id);

        $actorMaster = Actor::negocio(3, Rol::Master, Nivel::Master, $master->id);

        $this->assertTrue($this->politica->puedeCrear($actorMaster, Rol::Banca, $master)->esPermitido());
        $this->assertTrue($this->politica->puedeCrear($actorMaster, Rol::Grupo, $banca)->esPermitido());
        $this->assertTrue($this->politica->puedeCrear($actorMaster, Rol::Agencia, $banca)->esDenegado());
        $this->assertTrue($this->politica->puedeCrear($actorMaster, Rol::Banca, $banca)->esDenegado());
        $this->assertTrue($this->politica->puedeCrear($actorMaster, Rol::SuperMaster, $master)->esDenegado());

        $actorBanca = Actor::negocio(4, Rol::Banca, Nivel::Banca, $banca->id);

        $this->assertTrue($this->politica->puedeCrear($actorBanca, Rol::Grupo, $banca)->esPermitido());
        $this->assertTrue($this->politica->puedeCrear($actorBanca, Rol::Agencia, $grupo)->esPermitido());
    }

    public function test_crear_fuera_de_alcance_denegado(): void
    {
        $super = $this->superMaster(1);
        $masterA = $this->master(10, $super->id);
        $masterB = $this->master(20, $super->id);
        $bancaB = $this->banca(200, $masterB->id, $super->id);

        $actorA = Actor::negocio(3, Rol::Master, Nivel::Master, $masterA->id);

        $this->assertTrue($this->politica->puedeCrear($actorA, Rol::Banca, $bancaB)->esDenegado());
    }

    public function test_nodo_sin_cadena_fuera_de_raiz_es_denegado(): void
    {
        $super = $this->superMaster(1);
        $master = $this->master(10, $super->id);
        $bancaSinCadena = new NodoJerarquico(new NodoId(Nivel::Banca, 100), $master->id);

        $actor = Actor::negocio(3, Rol::Master, Nivel::Master, $master->id);

        $this->assertTrue($this->politica->puedeGestionar($actor, $bancaSinCadena)->esDenegado());
    }

    public function test_actor_de_negocio_sin_raices_deniega_todo(): void
    {
        $super = $this->superMaster(1);
        $master = $this->master(10, $super->id);
        $banca = $this->banca(100, $master->id, $super->id);
        $actor = Actor::negocio(3, Rol::Master, Nivel::Master);

        $this->assertTrue($this->politica->visibilidad($actor, new Recurso($banca))->esVacio());
        $this->assertTrue($this->politica->puedeGestionar($actor, $banca)->esDenegado());
    }

    private function superMaster(int $id): NodoJerarquico
    {
        return new NodoJerarquico(new NodoId(Nivel::SuperMaster, $id));
    }

    private function master(int $id, NodoId $super): NodoJerarquico
    {
        return new NodoJerarquico(
            new NodoId(Nivel::Master, $id),
            $super,
            true,
            new CadenaJerarquica([$super]),
        );
    }

    private function banca(int $id, NodoId $master, NodoId $super): NodoJerarquico
    {
        return new NodoJerarquico(
            new NodoId(Nivel::Banca, $id),
            $master,
            true,
            new CadenaJerarquica([$super, $master]),
        );
    }

    private function grupo(int $id, NodoId $banca, NodoId $master, NodoId $super): NodoJerarquico
    {
        return new NodoJerarquico(
            new NodoId(Nivel::Grupo, $id),
            $banca,
            true,
            new CadenaJerarquica([$super, $master, $banca]),
        );
    }
}
