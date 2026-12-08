<?php

namespace Tests\Feature;

use App\Models\ContadorVenta;
use App\Services\ContadorVentasService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class ContadorVentasServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_permite_hasta_el_limite_y_persiste_el_acumulado(): void
    {
        $servicio = app(ContadorVentasService::class);

        $primera = $servicio->evaluarYRegistrar('banca', 1, 10, 'bs', 600, 1_000);
        $segunda = $servicio->evaluarYRegistrar('banca', 1, 10, 'bs', 500, 1_000);

        $this->assertTrue($primera->esPermitido());
        $this->assertFalse($segunda->esPermitido());
        $this->assertSame(600, (int) ContadorVenta::firstOrFail()->acumulado_centavos);
        $this->assertSame(1, ContadorVenta::count());
    }

    public function test_venta_exacta_agota_el_restante(): void
    {
        $servicio = app(ContadorVentasService::class);

        $resultado = $servicio->evaluarYRegistrar('banca', 1, 10, 'bs', 1_000, 1_000);

        $this->assertTrue($resultado->esPermitido());
        $this->assertSame(0, $resultado->restanteCentavos);
    }

    public function test_moneda_invalida_deniega(): void
    {
        $servicio = app(ContadorVentasService::class);

        $resultado = $servicio->evaluarYRegistrar('banca', 1, 10, 'eur', 100, 1_000);

        $this->assertFalse($resultado->esPermitido());
        $this->assertSame(0, ContadorVenta::count());
    }

    public function test_contadores_separados_por_juego_y_moneda(): void
    {
        $servicio = app(ContadorVentasService::class);

        $servicio->evaluarYRegistrar('banca', 1, 10, 'bs', 600, 1_000);
        $servicio->evaluarYRegistrar('banca', 1, 11, 'bs', 600, 1_000);
        $servicio->evaluarYRegistrar('banca', 1, 10, 'usd', 600, 1_000);

        $this->assertSame(3, ContadorVenta::count());
    }
}
