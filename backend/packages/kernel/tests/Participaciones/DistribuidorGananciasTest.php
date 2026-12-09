<?php

namespace Lotto\Kernel\Tests\Participaciones;

use Lotto\Kernel\Limites\Domain\Moneda;
use Lotto\Kernel\Participaciones\Domain\DistribuidorGanancias;
use Lotto\Kernel\Participaciones\Domain\EntidadRef;
use Lotto\Kernel\Participaciones\Domain\Monto;
use Lotto\Kernel\Participaciones\Domain\NodoParticipacion;
use Lotto\Kernel\Participaciones\Domain\Porcentaje;
use PHPUnit\Framework\TestCase;

final class DistribuidorGananciasTest extends TestCase
{
    public function test_reparte_y_suma_el_total(): void
    {
        $master = new EntidadRef('master', 1);
        $banca = new EntidadRef('banca', 10);
        $grupo = new EntidadRef('grupo', 100);

        $arbol = new NodoParticipacion(
            $master,
            Porcentaje::cien(),
            [
                new NodoParticipacion(
                    $banca,
                    Porcentaje::desdeBps(1_000),
                    [
                        new NodoParticipacion($grupo, Porcentaje::desdeBps(400)),
                    ],
                ),
            ],
        );

        $distribucion = (new DistribuidorGanancias)->distribuir(
            new Monto(400_000, Moneda::Bs),
            $arbol,
        );

        $this->assertSame(400_000, $distribucion->sumaRetenida()->centavos);
        $this->assertSame(360_000, $distribucion->montoDe($master)?->centavos);
        $this->assertSame(24_000, $distribucion->montoDe($banca)?->centavos);
        $this->assertSame(16_000, $distribucion->montoDe($grupo)?->centavos);
    }

    public function test_hijo_inactivo_deja_su_parte_en_el_padre(): void
    {
        $master = new EntidadRef('master', 1);
        $banca = new EntidadRef('banca', 10);

        $arbol = new NodoParticipacion(
            $master,
            Porcentaje::cien(),
            [
                new NodoParticipacion(
                    $banca,
                    Porcentaje::desdeBps(1_000),
                    [],
                    activa: false,
                ),
            ],
        );

        $distribucion = (new DistribuidorGanancias)->distribuir(
            new Monto(100_000, Moneda::Bs),
            $arbol,
        );

        $this->assertSame(100_000, $distribucion->sumaRetenida()->centavos);
        $this->assertSame(100_000, $distribucion->montoDe($master)?->centavos);
        $this->assertSame(0, $distribucion->montoDe($banca)?->centavos);
    }

    public function test_largest_remainder_no_pierde_centavos(): void
    {
        $master = new EntidadRef('master', 1);
        $bancaA = new EntidadRef('banca', 10);
        $bancaB = new EntidadRef('banca', 11);

        $arbol = new NodoParticipacion(
            $master,
            Porcentaje::cien(),
            [
                new NodoParticipacion($bancaA, Porcentaje::desdeBps(3_333)),
                new NodoParticipacion($bancaB, Porcentaje::desdeBps(3_333)),
            ],
        );

        $distribucion = (new DistribuidorGanancias)->distribuir(
            new Monto(100, Moneda::Bs),
            $arbol,
        );

        $this->assertSame(100, $distribucion->sumaRetenida()->centavos);
    }
}
