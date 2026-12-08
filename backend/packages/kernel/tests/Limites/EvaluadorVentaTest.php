<?php

namespace Lotto\Kernel\Tests\Limites;

use Lotto\Kernel\Limites\Domain\ContadorVentas;
use Lotto\Kernel\Limites\Domain\EvaluadorVenta;
use Lotto\Kernel\Limites\Domain\LimiteVentas;
use Lotto\Kernel\Limites\Domain\Moneda;
use PHPUnit\Framework\TestCase;

final class EvaluadorVentaTest extends TestCase
{
    private EvaluadorVenta $evaluador;

    protected function setUp(): void
    {
        $this->evaluador = new EvaluadorVenta;
    }

    public function test_permite_hasta_el_limite_acumulado(): void
    {
        $limite = new LimiteVentas(Moneda::Bs, 10_000);
        $contador = new ContadorVentas(Moneda::Bs, 6_000);

        $resultado = $this->evaluador->evaluar($limite, $contador, 4_000);

        $this->assertTrue($resultado->esPermitido());
        $this->assertSame(0, $resultado->restanteCentavos);

        $excedido = $this->evaluador->evaluar($limite, $contador, 4_001);

        $this->assertFalse($excedido->esPermitido());
        $this->assertSame(4_000, $excedido->restanteCentavos);
    }

    public function test_deniega_monto_no_positivo(): void
    {
        $limite = new LimiteVentas(Moneda::Bs, 10_000);
        $contador = new ContadorVentas(Moneda::Bs);

        $this->assertFalse($this->evaluador->evaluar($limite, $contador, 0)->esPermitido());
        $this->assertFalse($this->evaluador->evaluar($limite, $contador, -1)->esPermitido());
    }

    public function test_deniega_moneda_distinta(): void
    {
        $limite = new LimiteVentas(Moneda::Bs, 10_000);
        $contador = new ContadorVentas(Moneda::Usd, 0);

        $resultado = $this->evaluador->evaluar($limite, $contador, 100);

        $this->assertFalse($resultado->esPermitido());
        $this->assertStringContainsString('moneda', $resultado->motivo);
    }

    public function test_contador_registra_sin_reiniciar(): void
    {
        $contador = new ContadorVentas(Moneda::Bs, 2_000);
        $contador = $contador->registrar(3_000);
        $contador = $contador->registrar(1_000);

        $this->assertSame(6_000, $contador->acumuladoCentavos);
        $this->assertSame(4_000, $contador->restante(new LimiteVentas(Moneda::Bs, 10_000)));
    }

    public function test_restante_nunca_es_negativo(): void
    {
        $contador = new ContadorVentas(Moneda::Bs, 12_000);

        $this->assertSame(0, $contador->restante(new LimiteVentas(Moneda::Bs, 10_000)));
    }
}
