<?php

namespace Lotto\Kernel\Tests\Participaciones;

use InvalidArgumentException;
use Lotto\Kernel\Participaciones\Domain\Porcentaje;
use PHPUnit\Framework\TestCase;

final class PorcentajeTest extends TestCase
{
    public function test_convierte_porcentaje_a_bps_y_de_vuelta(): void
    {
        $porcentaje = Porcentaje::desdePorcentaje('12.50');

        $this->assertSame(1_250, $porcentaje->bps);
        $this->assertSame('12.50', $porcentaje->aPorcentaje());
    }

    public function test_rechaza_fuera_de_rango(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Porcentaje::desdeBps(10_001);
    }

    public function test_resta_no_permite_negativos(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Porcentaje::desdeBps(100)->restar(Porcentaje::desdeBps(101));
    }
}
