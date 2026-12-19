<?php

namespace Lotto\Kernel\Tests\Cierre;

use Lotto\Kernel\Cierre\Domain\Arqueo;
use PHPUnit\Framework\TestCase;

final class ArqueoTest extends TestCase
{
    public function test_sin_arqueo_la_diferencia_queda_nula_por_moneda(): void
    {
        $diferencias = Arqueo::diferencias(null, null, 100.0, 10.0);

        $this->assertNull($diferencias['faltante_sobrante_bs']);
        $this->assertNull($diferencias['faltante_sobrante_usd']);
    }

    public function test_arqueo_menor_al_efectivo_da_faltante_negativo(): void
    {
        $diferencias = Arqueo::diferencias(80.0, null, 100.0, 10.0);

        $this->assertSame(-20.0, $diferencias['faltante_sobrante_bs']);
        $this->assertNull($diferencias['faltante_sobrante_usd']);
    }

    public function test_arqueo_mayor_al_efectivo_da_sobrante_positivo(): void
    {
        $diferencias = Arqueo::diferencias(120.0, 15.0, 100.0, 10.0);

        $this->assertSame(20.0, $diferencias['faltante_sobrante_bs']);
        $this->assertSame(5.0, $diferencias['faltante_sobrante_usd']);
    }

    public function test_arqueo_exacto_concilia_en_cero(): void
    {
        $diferencias = Arqueo::diferencias(100.0, 10.0, 100.0, 10.0);

        $this->assertSame(0.0, $diferencias['faltante_sobrante_bs']);
        $this->assertSame(0.0, $diferencias['faltante_sobrante_usd']);
    }

    public function test_diferencia_se_redondea_a_dos_decimales(): void
    {
        $diferencias = Arqueo::diferencias(10.006, null, 0.0, 0.0);

        $this->assertSame(10.01, $diferencias['faltante_sobrante_bs']);
    }

    public function test_arqueo_de_una_sola_moneda_no_afecta_la_otra(): void
    {
        $diferencias = Arqueo::diferencias(null, 4.0, 100.0, 10.0);

        $this->assertNull($diferencias['faltante_sobrante_bs']);
        $this->assertSame(-6.0, $diferencias['faltante_sobrante_usd']);
    }
}
