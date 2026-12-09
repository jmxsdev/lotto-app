<?php

namespace Lotto\Kernel\Tests\Participaciones;

use Lotto\Kernel\Participaciones\Domain\EntidadRef;
use Lotto\Kernel\Participaciones\Domain\NodoParticipacion;
use Lotto\Kernel\Participaciones\Domain\PoliticaParticipacion;
use Lotto\Kernel\Participaciones\Domain\Porcentaje;
use PHPUnit\Framework\TestCase;

final class PoliticaParticipacionTest extends TestCase
{
    public function test_retenido_es_lo_no_asignado(): void
    {
        $politica = new PoliticaParticipacion;

        $retenido = $politica->retenido(
            Porcentaje::desdeBps(1_000),
            Porcentaje::desdeBps(400),
            Porcentaje::desdeBps(100),
        );

        $this->assertSame(500, $retenido->bps);
    }

    public function test_deniega_suma_mayor_al_padre(): void
    {
        $politica = new PoliticaParticipacion;

        $decision = $politica->validarAsignacion(
            Porcentaje::desdeBps(1_000),
            Porcentaje::desdeBps(900),
            Porcentaje::desdeBps(200),
        );

        $this->assertTrue($decision->esDenegado());
    }

    public function test_valida_arbol_completo(): void
    {
        $politica = new PoliticaParticipacion;

        $arbol = new NodoParticipacion(
            new EntidadRef('master', 1),
            Porcentaje::cien(),
            [
                new NodoParticipacion(
                    new EntidadRef('banca', 10),
                    Porcentaje::desdeBps(4_000),
                ),
            ],
        );

        $this->assertTrue($politica->validarNodo($arbol)->esPermitido());
    }
}
