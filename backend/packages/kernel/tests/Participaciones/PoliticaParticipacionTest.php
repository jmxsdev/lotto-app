<?php

namespace Lotto\Kernel\Tests\Participaciones;

use Lotto\Kernel\Participaciones\Domain\EntidadRef;
use Lotto\Kernel\Participaciones\Domain\NodoParticipacion;
use Lotto\Kernel\Participaciones\Domain\PoliticaParticipacion;
use Lotto\Kernel\Participaciones\Domain\Porcentaje;
use PHPUnit\Framework\TestCase;

final class PoliticaParticipacionTest extends TestCase
{
    public function test_retenido_es_la_parte_no_asignada_del_padre(): void
    {
        $politica = new PoliticaParticipacion;

        $retenido = $politica->retenido(
            Porcentaje::desdeBps(4_000),
            Porcentaje::desdeBps(1_000),
        );

        $this->assertSame(5_000, $retenido->bps);
    }

    public function test_deniega_suma_de_hijos_mayor_al_cien_porciento_del_padre(): void
    {
        $politica = new PoliticaParticipacion;

        $decision = $politica->validarAsignacion(
            Porcentaje::desdeBps(9_000),
            Porcentaje::desdeBps(2_000),
        );

        $this->assertTrue($decision->esDenegado());
    }

    public function test_permite_hijo_mayor_que_el_asignado_del_padre_si_no_supera_su_propio_total(): void
    {
        $politica = new PoliticaParticipacion;

        $arbol = new NodoParticipacion(
            new EntidadRef('master', 1),
            Porcentaje::desdeBps(1_000),
            [
                new NodoParticipacion(
                    new EntidadRef('banca', 10),
                    Porcentaje::desdeBps(5_000),
                ),
            ],
        );

        $this->assertTrue($politica->validarNodo($arbol)->esPermitido());
    }

    public function test_permite_porcentajes_latentes_bajo_un_nodo_en_cero(): void
    {
        $politica = new PoliticaParticipacion;

        $arbol = new NodoParticipacion(
            new EntidadRef('super_master', 1),
            Porcentaje::cien(),
            [
                new NodoParticipacion(
                    new EntidadRef('master', 1),
                    Porcentaje::cero(),
                    [
                        new NodoParticipacion(
                            new EntidadRef('banca', 10),
                            Porcentaje::desdeBps(5_000),
                        ),
                    ],
                ),
            ],
        );

        $this->assertTrue($politica->validarNodo($arbol)->esPermitido());
    }
}
