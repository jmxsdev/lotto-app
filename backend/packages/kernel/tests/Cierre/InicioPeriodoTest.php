<?php

namespace Lotto\Kernel\Tests\Cierre;

use DateTimeImmutable;
use Lotto\Kernel\Cierre\Domain\InicioPeriodo;
use PHPUnit\Framework\TestCase;

final class InicioPeriodoTest extends TestCase
{
    public function test_inicio_continua_desde_el_fin_del_ultimo_cierre(): void
    {
        $finUltimoCierre = new DateTimeImmutable('2026-08-12 10:00:00');
        $primeraApuesta = new DateTimeImmutable('2026-08-12 08:00:00');
        $fechaFin = new DateTimeImmutable('2026-08-12 12:00:00');

        $this->assertSame(
            $finUltimoCierre->format('c'),
            InicioPeriodo::resolver($finUltimoCierre, $primeraApuesta, $fechaFin)->format('c'),
        );
    }

    public function test_sin_cierre_previo_inicia_en_la_primera_apuesta(): void
    {
        $primeraApuesta = new DateTimeImmutable('2026-08-12 08:00:00');
        $fechaFin = new DateTimeImmutable('2026-08-12 12:00:00');

        $this->assertSame(
            $primeraApuesta->format('c'),
            InicioPeriodo::resolver(null, $primeraApuesta, $fechaFin)->format('c'),
        );
    }

    public function test_sin_cierre_ni_apuestas_inicia_en_el_propio_fin(): void
    {
        $fechaFin = new DateTimeImmutable('2026-08-12 12:00:00');

        $this->assertSame(
            $fechaFin->format('c'),
            InicioPeriodo::resolver(null, null, $fechaFin)->format('c'),
        );
    }

    public function test_cierre_anterior_inmediatamente_previo_al_fin_no_deja_hueco(): void
    {
        $finUltimoCierre = new DateTimeImmutable('2026-08-11 23:59:59');
        $fechaFin = new DateTimeImmutable('2026-08-12 00:00:00');

        $inicio = InicioPeriodo::resolver($finUltimoCierre, null, $fechaFin);

        $this->assertSame('2026-08-11 23:59:59', $inicio->format('Y-m-d H:i:s'));
    }
}
