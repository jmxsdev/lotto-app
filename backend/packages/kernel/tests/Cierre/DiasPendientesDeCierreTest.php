<?php

namespace Lotto\Kernel\Tests\Cierre;

use DateTimeImmutable;
use DateTimeZone;
use Lotto\Kernel\Cierre\Domain\DiasPendientesDeCierre;
use PHPUnit\Framework\TestCase;

final class DiasPendientesDeCierreTest extends TestCase
{
    private function caracas(string $fecha): DateTimeImmutable
    {
        return new DateTimeImmutable($fecha, new DateTimeZone('America/Caracas'));
    }

    /**
     * @param  list<DateTimeImmutable>  $dias
     * @return list<string>
     */
    private function fechas(array $dias): array
    {
        return array_map(static fn (DateTimeImmutable $dia): string => $dia->format('Y-m-d'), $dias);
    }

    public function test_sin_ultimo_automatico_solo_queda_pendiente_ayer(): void
    {
        $dias = DiasPendientesDeCierre::enumerar(
            ultimoDiaCierre: null,
            creacionTaquilla: $this->caracas('2026-08-01 09:00:00'),
            hoy: $this->caracas('2026-08-12 00:05:00'),
        );

        $this->assertSame(['2026-08-11'], $this->fechas($dias));
    }

    public function test_con_ultimo_automatico_enumera_desde_el_dia_siguiente_hasta_ayer(): void
    {
        $dias = DiasPendientesDeCierre::enumerar(
            ultimoDiaCierre: $this->caracas('2026-08-08 00:00:00'),
            creacionTaquilla: $this->caracas('2026-07-01 09:00:00'),
            hoy: $this->caracas('2026-08-12 00:05:00'),
        );

        $this->assertSame(
            ['2026-08-09', '2026-08-10', '2026-08-11'],
            $this->fechas($dias),
        );
    }

    public function test_ultimo_automatico_en_ayer_no_deja_dias_pendientes(): void
    {
        $dias = DiasPendientesDeCierre::enumerar(
            ultimoDiaCierre: $this->caracas('2026-08-11 00:00:00'),
            creacionTaquilla: $this->caracas('2026-07-01 09:00:00'),
            hoy: $this->caracas('2026-08-12 00:05:00'),
        );

        $this->assertSame([], $dias);
    }

    public function test_taquilla_creada_hoy_no_tiene_dias_pendientes(): void
    {
        $dias = DiasPendientesDeCierre::enumerar(
            ultimoDiaCierre: null,
            creacionTaquilla: $this->caracas('2026-08-12 09:00:00'),
            hoy: $this->caracas('2026-08-12 23:00:00'),
        );

        $this->assertSame([], $dias);
    }

    public function test_no_enumera_dias_anteriores_a_la_creacion_de_la_taquilla(): void
    {
        $dias = DiasPendientesDeCierre::enumerar(
            ultimoDiaCierre: $this->caracas('2026-08-05 00:00:00'),
            creacionTaquilla: $this->caracas('2026-08-10 09:00:00'),
            hoy: $this->caracas('2026-08-12 00:05:00'),
        );

        $this->assertSame(['2026-08-10', '2026-08-11'], $this->fechas($dias));
    }

    public function test_taquilla_creada_ayer_alcanza_a_cerrar_ayer(): void
    {
        $dias = DiasPendientesDeCierre::enumerar(
            ultimoDiaCierre: null,
            creacionTaquilla: $this->caracas('2026-08-11 09:00:00'),
            hoy: $this->caracas('2026-08-12 00:05:00'),
        );

        $this->assertSame(['2026-08-11'], $this->fechas($dias));
    }

    public function test_el_dia_en_curso_nunca_se_enumera(): void
    {
        $dias = DiasPendientesDeCierre::enumerar(
            ultimoDiaCierre: $this->caracas('2026-08-10 00:00:00'),
            creacionTaquilla: $this->caracas('2026-08-01 09:00:00'),
            hoy: $this->caracas('2026-08-12 00:05:00'),
        );

        $this->assertNotContains('2026-08-12', $this->fechas($dias));
    }

    public function test_dias_se_devuelven_a_medianoche_de_la_zona_de_hoy(): void
    {
        $dias = DiasPendientesDeCierre::enumerar(
            ultimoDiaCierre: null,
            creacionTaquilla: $this->caracas('2026-08-01 09:00:00'),
            hoy: $this->caracas('2026-08-12 00:05:00'),
        );

        $this->assertCount(1, $dias);
        $this->assertSame('00:00:00', $dias[0]->format('H:i:s'));
        $this->assertSame('America/Caracas', $dias[0]->getTimezone()->getName());
    }

    public function test_ultimo_automatico_con_hora_se_normaliza_al_dia(): void
    {
        $dias = DiasPendientesDeCierre::enumerar(
            ultimoDiaCierre: $this->caracas('2026-08-11 23:59:59'),
            creacionTaquilla: $this->caracas('2026-08-01 09:00:00'),
            hoy: $this->caracas('2026-08-12 00:05:00'),
        );

        $this->assertSame([], $dias);
    }
}
