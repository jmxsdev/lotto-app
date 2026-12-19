<?php

namespace Lotto\Kernel\Tests\Cierre;

use DateTimeImmutable;
use DateTimeZone;
use Lotto\Kernel\Cierre\Domain\VentanaDiaCalendario;
use PHPUnit\Framework\TestCase;

final class VentanaDiaCalendarioTest extends TestCase
{
    public function test_ventana_abarca_el_dia_calendario_del_instante(): void
    {
        $ventana = VentanaDiaCalendario::delInstante(new DateTimeImmutable('2026-08-12 12:34:56'));

        $this->assertSame('2026-08-12 00:00:00', $ventana->inicio->format('Y-m-d H:i:s'));
        $this->assertSame('2026-08-13 00:00:00', $ventana->fin->format('Y-m-d H:i:s'));
    }

    public function test_ventana_usa_la_zona_del_instante_recibido(): void
    {
        $instante = new DateTimeImmutable('2026-08-12 00:30:00', new DateTimeZone('America/Caracas'));
        $ventana = VentanaDiaCalendario::delInstante($instante);

        $this->assertSame('America/Caracas', $ventana->inicio->getTimezone()->getName());
        $this->assertSame('2026-08-12', $ventana->inicio->format('Y-m-d'));
    }

    public function test_el_dia_se_resuelve_con_la_zona_del_instante_recibido(): void
    {
        // El mismo instante es 2026-08-11 22:00 en Caracas y 2026-08-12 02:00
        // en UTC: cada ventana usa los límites de SU zona.
        $instanteUtc = new DateTimeImmutable('2026-08-12 02:00:00', new DateTimeZone('UTC'));
        $instanteCaracas = $instanteUtc->setTimezone(new DateTimeZone('America/Caracas'));

        $ventanaUtc = VentanaDiaCalendario::delInstante($instanteUtc);
        $ventanaCaracas = VentanaDiaCalendario::delInstante($instanteCaracas);

        $this->assertSame('2026-08-12', $ventanaUtc->inicio->format('Y-m-d'));
        $this->assertSame('2026-08-11', $ventanaCaracas->inicio->format('Y-m-d'));
    }

    public function test_contiene_el_inicio_y_excluye_el_fin(): void
    {
        $ventana = VentanaDiaCalendario::delInstante(new DateTimeImmutable('2026-08-12 12:00:00'));

        $this->assertTrue($ventana->contiene(new DateTimeImmutable('2026-08-12 00:00:00')));
        $this->assertTrue($ventana->contiene(new DateTimeImmutable('2026-08-12 23:59:59')));
        $this->assertFalse($ventana->contiene(new DateTimeImmutable('2026-08-13 00:00:00')));
        $this->assertFalse($ventana->contiene(new DateTimeImmutable('2026-08-11 23:59:59')));
    }

    public function test_contiene_compara_instantes_aunque_vengan_en_otra_zona(): void
    {
        $ventana = VentanaDiaCalendario::delInstante(
            new DateTimeImmutable('2026-08-12 12:00:00', new DateTimeZone('America/Caracas')),
        );

        $this->assertTrue(
            $ventana->contiene(new DateTimeImmutable('2026-08-12 16:30:00', new DateTimeZone('UTC'))),
        );
        $this->assertFalse(
            $ventana->contiene(new DateTimeImmutable('2026-08-12 03:00:00', new DateTimeZone('UTC'))),
        );
    }
}
