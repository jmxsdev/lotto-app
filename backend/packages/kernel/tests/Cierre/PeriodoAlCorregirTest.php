<?php

namespace Lotto\Kernel\Tests\Cierre;

use DateTimeImmutable;
use Lotto\Kernel\Cierre\Domain\PeriodoAlCorregir;
use PHPUnit\Framework\TestCase;

final class PeriodoAlCorregirTest extends TestCase
{
    /**
     * @return array<string, mixed>
     */
    private function fila(): array
    {
        return [
            'fecha_inicio' => new DateTimeImmutable('2026-08-12 08:00:00'),
            'fecha_fin' => new DateTimeImmutable('2026-08-12 14:00:00'),
            'arqueo_efectivo_bs' => 480.0,
            'arqueo_efectivo_usd' => 12.5,
        ];
    }

    public function test_fechas_del_periodo_se_conservan(): void
    {
        $periodo = PeriodoAlCorregir::deFila($this->fila());

        $this->assertSame('2026-08-12 08:00:00', $periodo->fechaInicio->format('Y-m-d H:i:s'));
        $this->assertSame('2026-08-12 14:00:00', $periodo->fechaFin->format('Y-m-d H:i:s'));
    }

    public function test_arqueo_presente_actualiza_el_valor(): void
    {
        $periodo = PeriodoAlCorregir::deFila($this->fila());

        $arqueo = $periodo->resolverArqueo(['arqueo_efectivo_bs' => 500, 'arqueo_efectivo_usd' => 20]);

        $this->assertSame(500.0, $arqueo['arqueo_efectivo_bs']);
        $this->assertSame(20.0, $arqueo['arqueo_efectivo_usd']);
    }

    public function test_arqueo_nulo_presente_limpia_la_moneda(): void
    {
        $periodo = PeriodoAlCorregir::deFila($this->fila());

        $arqueo = $periodo->resolverArqueo(['arqueo_efectivo_bs' => null]);

        $this->assertNull($arqueo['arqueo_efectivo_bs']);
        $this->assertSame(12.5, $arqueo['arqueo_efectivo_usd']);
    }

    public function test_arqueo_ausente_conserva_el_valor_actual(): void
    {
        $periodo = PeriodoAlCorregir::deFila($this->fila());

        $arqueo = $periodo->resolverArqueo([]);

        $this->assertSame(480.0, $arqueo['arqueo_efectivo_bs']);
        $this->assertSame(12.5, $arqueo['arqueo_efectivo_usd']);
    }

    public function test_fila_sin_arqueo_conserva_nulos(): void
    {
        $periodo = PeriodoAlCorregir::deFila([
            'fecha_inicio' => new DateTimeImmutable('2026-08-12 08:00:00'),
            'fecha_fin' => new DateTimeImmutable('2026-08-12 23:59:59'),
            'arqueo_efectivo_bs' => null,
            'arqueo_efectivo_usd' => null,
        ]);

        $arqueo = $periodo->resolverArqueo([]);

        $this->assertNull($arqueo['arqueo_efectivo_bs']);
        $this->assertNull($arqueo['arqueo_efectivo_usd']);
    }

    public function test_resolver_arqueo_no_altera_las_fechas(): void
    {
        $periodo = PeriodoAlCorregir::deFila($this->fila());

        $periodo->resolverArqueo(['arqueo_efectivo_bs' => null, 'arqueo_efectivo_usd' => null]);

        $this->assertSame('2026-08-12 08:00:00', $periodo->fechaInicio->format('Y-m-d H:i:s'));
        $this->assertSame('2026-08-12 14:00:00', $periodo->fechaFin->format('Y-m-d H:i:s'));
    }
}
