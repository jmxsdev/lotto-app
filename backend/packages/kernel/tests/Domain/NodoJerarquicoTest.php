<?php

namespace Lotto\Kernel\Tests\Domain;

use Lotto\Kernel\Identidad\Domain\Nivel;
use Lotto\Kernel\Jerarquia\Domain\CadenaJerarquica;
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

    public function test_nivel_deriva_del_id(): void
    {
        $nodo = new NodoJerarquico(
            new NodoId(Nivel::Banca, 3),
            new NodoId(Nivel::Master, 2),
        );

        $this->assertSame(Nivel::Banca, $nodo->nivel());
    }

    public function test_banca_sin_padre_es_invalida(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new NodoJerarquico(new NodoId(Nivel::Banca, 1));
    }

    public function test_padre_de_nivel_incorrecto_es_invalido(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new NodoJerarquico(
            new NodoId(Nivel::Banca, 1),
            new NodoId(Nivel::SuperMaster, 2),
        );
    }

    public function test_super_master_con_padre_es_invalido(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new NodoJerarquico(
            new NodoId(Nivel::SuperMaster, 1),
            new NodoId(Nivel::SuperMaster, 2),
        );
    }

    public function test_hijo_con_cadena_coherente(): void
    {
        $super = new NodoId(Nivel::SuperMaster, 1);
        $master = new NodoId(Nivel::Master, 2);
        $banca = new NodoId(Nivel::Banca, 3);
        $cadena = new CadenaJerarquica([$super, $master]);

        $nodo = new NodoJerarquico($banca, $master, true, $cadena);

        $this->assertSame($cadena, $nodo->cadena);
    }

    public function test_rechaza_cadena_que_no_termina_en_el_padre(): void
    {
        $super = new NodoId(Nivel::SuperMaster, 1);
        $master = new NodoId(Nivel::Master, 2);
        $banca = new NodoId(Nivel::Banca, 3);
        $cadena = new CadenaJerarquica([$super]);

        $this->expectException(\InvalidArgumentException::class);

        new NodoJerarquico($banca, $master, true, $cadena);
    }

    public function test_raiz_rechaza_cadena_de_ancestros(): void
    {
        $super = new NodoId(Nivel::SuperMaster, 1);
        $cadena = new CadenaJerarquica([$super]);

        $this->expectException(\InvalidArgumentException::class);

        new NodoJerarquico($super, null, true, $cadena);
    }

    public function test_hijo_con_cadena_vacia_es_invalido(): void
    {
        $super = new NodoId(Nivel::SuperMaster, 1);
        $cadena = new CadenaJerarquica([]);

        $this->expectException(\InvalidArgumentException::class);

        new NodoJerarquico(new NodoId(Nivel::Master, 2), $super, true, $cadena);
    }
}
