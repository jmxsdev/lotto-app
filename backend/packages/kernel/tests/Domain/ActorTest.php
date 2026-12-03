<?php

namespace Lotto\Kernel\Tests\Domain;

use Lotto\Kernel\Identidad\Domain\Nivel;
use Lotto\Kernel\Identidad\Domain\Rol;
use Lotto\Kernel\Identidad\Domain\TipoActor;
use Lotto\Kernel\Jerarquia\Domain\Actor;
use Lotto\Kernel\Jerarquia\Domain\NodoId;
use PHPUnit\Framework\TestCase;

final class ActorTest extends TestCase
{
    public function test_actor_de_sistema_no_tiene_rol_ni_raices(): void
    {
        $actor = Actor::sistema(1);

        $this->assertTrue($actor->esSistema());
        $this->assertFalse($actor->esNegocio());
        $this->assertNull($actor->rol);
        $this->assertNull($actor->nivel);
        $this->assertSame([], $actor->raices());
    }

    public function test_actor_de_negocio_conserva_rol_nivel_y_raices(): void
    {
        $raiz = new NodoId(Nivel::Master, 10);
        $actor = Actor::negocio(2, Rol::Master, Nivel::Master, $raiz);

        $this->assertTrue($actor->esNegocio());
        $this->assertFalse($actor->esSistema());
        $this->assertSame(Rol::Master, $actor->rol);
        $this->assertSame(Nivel::Master, $actor->nivel);
        $this->assertSame([$raiz], $actor->raices());
    }

    public function test_rechaza_usuario_id_no_positivo(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new Actor(0, TipoActor::Sistema);
    }

    public function test_actor_de_sistema_rechaza_rol(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new Actor(1, TipoActor::Sistema, Rol::Master);
    }

    public function test_actor_de_sistema_rechaza_nivel(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new Actor(1, TipoActor::Sistema, null, Nivel::Master);
    }

    public function test_actor_de_sistema_rechaza_raices(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new Actor(1, TipoActor::Sistema, null, null, [
            new NodoId(Nivel::SuperMaster, 1),
        ]);
    }

    public function test_actor_de_negocio_requiere_rol_y_nivel(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new Actor(2, TipoActor::Negocio);
    }

    public function test_actor_de_negocio_exige_nivel_coherente_con_rol(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new Actor(2, TipoActor::Negocio, Rol::Master, Nivel::Banca);
    }

    public function test_actor_de_negocio_rechaza_raiz_de_otro_nivel(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new Actor(2, TipoActor::Negocio, Rol::Master, Nivel::Master, [
            new NodoId(Nivel::Banca, 7),
        ]);
    }

    public function test_actor_de_negocio_acepta_raiz_de_su_nivel(): void
    {
        $raiz = new NodoId(Nivel::Master, 7);
        $actor = Actor::negocio(2, Rol::Master, Nivel::Master, $raiz);

        $this->assertSame([$raiz], $actor->raices());
    }

    public function test_rechaza_raices_que_no_son_nodo_id(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new Actor(2, TipoActor::Negocio, Rol::Master, Nivel::Master, ['no-es-un-nodo']);
    }
}
