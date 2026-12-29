<?php

namespace Lotto\Kernel\Tests\Participaciones;

use DateTimeImmutable;
use InvalidArgumentException;
use Lotto\Kernel\Jerarquia\Domain\EntidadRef;
use Lotto\Kernel\Participaciones\Domain\Participacion;
use Lotto\Kernel\Participaciones\Domain\Porcentaje;
use PHPUnit\Framework\TestCase;

final class ParticipacionTest extends TestCase
{
    private function participacion(?int $juegoId, ?DateTimeImmutable $hasta = null): Participacion
    {
        return new Participacion(
            padre: new EntidadRef('banca', 2),
            hijo: new EntidadRef('grupo', 7),
            juegoId: $juegoId,
            porcentaje: Porcentaje::desdeBps(1250),
            vigenteDesde: new DateTimeImmutable('2026-01-01'),
            vigenteHasta: $hasta,
        );
    }

    public function test_global_sin_juego_y_por_juego_se_distinguen(): void
    {
        $global = $this->participacion(null);
        $porJuego = $this->participacion(9);

        $this->assertTrue($global->esGlobal());
        $this->assertFalse($porJuego->esGlobal());
        $this->assertSame(9, $porJuego->juegoId);
        $this->assertSame('banca:2', $global->padre->clave());
        $this->assertSame('grupo:7', $global->hijo->clave());
        $this->assertSame(1250, $global->porcentaje->bps);
    }

    public function test_vigencia_respeta_desde_y_hasta(): void
    {
        $participacion = $this->participacion(null, new DateTimeImmutable('2026-06-01'));

        $this->assertTrue($participacion->vigenteEn(new DateTimeImmutable('2026-01-01')));
        $this->assertTrue($participacion->vigenteEn(new DateTimeImmutable('2026-05-31')));
        $this->assertFalse($participacion->vigenteEn(new DateTimeImmutable('2026-06-01')));
        $this->assertFalse($participacion->vigenteEn(new DateTimeImmutable('2025-12-31')));
    }

    public function test_juego_no_positivo_es_invalido(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->participacion(0);
    }

    public function test_vigencia_hasta_anterior_al_desde_es_invalida(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->participacion(null, new DateTimeImmutable('2025-12-31'));
    }
}
