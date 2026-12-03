<?php

namespace Lotto\Kernel\Tests\Domain;

use Lotto\Kernel\Identidad\Domain\Nivel;
use Lotto\Kernel\Jerarquia\Domain\CadenaJerarquica;
use Lotto\Kernel\Jerarquia\Domain\NodoId;
use PHPUnit\Framework\TestCase;

final class CadenaJerarquicaTest extends TestCase
{
    public function test_contiene_ancestros_y_calcula_profundidad(): void
    {
        $raiz = new NodoId(Nivel::SuperMaster, 1);
        $master = new NodoId(Nivel::Master, 2);
        $cadena = new CadenaJerarquica([$raiz, $master]);

        $this->assertTrue($cadena->contiene($raiz));
        $this->assertTrue($cadena->contiene($master));
        $this->assertFalse($cadena->contiene(new NodoId(Nivel::Banca, 2)));
        $this->assertSame(2, $cadena->profundidad());
        $this->assertFalse($cadena->esVacia());
    }

    public function test_acepta_cadena_completa_super_master_master_banca(): void
    {
        $cadena = new CadenaJerarquica([
            new NodoId(Nivel::SuperMaster, 1),
            new NodoId(Nivel::Master, 2),
            new NodoId(Nivel::Banca, 3),
        ]);

        $this->assertSame(3, $cadena->profundidad());
        $this->assertSame(Nivel::Banca, $cadena->ancestros()[2]->nivel);
    }

    public function test_cadena_vacia(): void
    {
        $cadena = new CadenaJerarquica([]);

        $this->assertTrue($cadena->esVacia());
        $this->assertSame(0, $cadena->profundidad());
        $this->assertSame([], $cadena->ancestros());
    }

    public function test_rechaza_orden_invertido(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new CadenaJerarquica([
            new NodoId(Nivel::Master, 2),
            new NodoId(Nivel::SuperMaster, 1),
        ]);
    }

    public function test_rechaza_duplicados(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new CadenaJerarquica([
            new NodoId(Nivel::SuperMaster, 1),
            new NodoId(Nivel::SuperMaster, 2),
        ]);
    }

    public function test_rechaza_cadena_que_no_empieza_en_super_master(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new CadenaJerarquica([
            new NodoId(Nivel::Banca, 1),
        ]);
    }

    public function test_reindexa_claves_asociativas(): void
    {
        $raiz = new NodoId(Nivel::SuperMaster, 1);
        $master = new NodoId(Nivel::Master, 2);
        $cadena = new CadenaJerarquica([10 => $raiz, 5 => $master]);

        $this->assertSame([0, 1], array_keys($cadena->ancestros()));
        $this->assertTrue($cadena->ancestros()[0]->es($raiz));
        $this->assertTrue($cadena->ancestros()[1]->es($master));
    }

    public function test_rechaza_elementos_que_no_son_nodo_id(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new CadenaJerarquica(['no-es-un-nodo']);
    }
}
