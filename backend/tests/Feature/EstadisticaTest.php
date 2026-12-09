<?php

namespace Tests\Feature;

use App\Models\Agencia;
use App\Models\Apuesta;
use App\Models\Banca;
use App\Models\ExchangeRate;
use App\Models\Grupo;
use App\Models\Juego;
use App\Models\Pago;
use App\Models\Taquilla;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\JuegoAnimalitosSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EstadisticaTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->seed(JuegoAnimalitosSeeder::class);
    }

    /**
     * 5.6 — test_time_series_zero_fills_gaps:
     * Apuestas en días 1, 3, 5 de un rango de 5 días deben producir
     * 5 buckets diarios con ceros en los días 2 y 4.
     */
    public function test_time_series_zero_fills_gaps()
    {
        $super = User::where('email', 'super@lotto.com')->first();
        $super->assignRole('super_master');

        ExchangeRate::create([
            'rate' => 36.50,
            'base_currency' => 'USD',
            'reference_date' => now(),
            'set_by' => $super->id,
            'is_active' => true,
        ]);

        $juego = Juego::where('slug', 'lotto-activo')->first();

        $banca = Banca::create(['name' => 'Banca Charts', 'code' => 'BCHART', 'active' => true, 'master_id' => $this->masterIdParaSuper()]);
        $grupo = Grupo::create(['name' => 'Grupo Charts', 'code' => 'GCHART', 'banca_id' => $banca->id, 'active' => true]);
        $taquilla = Taquilla::create(['name' => 'T-Charts', 'code' => 'TCHART', 'grupo_id' => $grupo->id, 'active' => true]);

        // Apuestas en días intercalados: 1, 3, 5
        $diasConDatos = ['2026-08-01', '2026-08-03', '2026-08-05'];
        foreach ($diasConDatos as $fecha) {
            Apuesta::create([
                'taquilla_id' => $taquilla->id,
                'juego_id' => $juego->id,
                'amount_bs' => 1000,
                'amount_usd' => 0,
                'exchange_rate_applied' => 36.50,
                'total_bs_equivalent' => 1000,
                'estado' => 'pendiente',
                'fecha_hora' => $fecha.' 10:00:00',
            ]);
        }

        $response = $this->actingAs($super, 'sanctum')
            ->getJson('/api/v1/estadisticas/rendimiento?fecha_desde=2026-08-01&fecha_hasta=2026-08-05');

        $response->assertStatus(200);
        $json = $response->json();

        // Verificar estructura
        $this->assertArrayHasKey('labels', $json);
        $this->assertArrayHasKey('series', $json);
        $this->assertArrayHasKey('ventas', $json['series']);
        $this->assertArrayHasKey('premios', $json['series']);
        $this->assertArrayHasKey('pagados', $json['series']);
        $this->assertArrayHasKey('vencidos', $json['series']);
        $this->assertArrayHasKey('devolucion', $json['series']);
        $this->assertArrayHasKey('saldo', $json['series']);

        // Deben ser 5 buckets (días 1 al 5)
        $this->assertCount(5, $json['labels']);
        $this->assertEquals('2026-08-01', $json['labels'][0]);
        $this->assertEquals('2026-08-05', $json['labels'][4]);

        // Los 6 series deben tener 5 elementos cada una
        foreach (['ventas', 'premios', 'pagados', 'vencidos', 'devolucion', 'saldo'] as $key) {
            $this->assertCount(5, $json['series'][$key], "Serie '$key' debe tener 5 elementos");
        }

        // Día 1 debe tener ventas = 1000 (índice 0)
        $this->assertEquals(1000, $json['series']['ventas'][0], 'Día 1 debe tener 1000 en ventas');
        $this->assertEquals(1000, $json['series']['saldo'][0], 'Día 1 debe tener 1000 en saldo');

        // Día 2 debe tener ceros (índice 1)
        $this->assertEquals(0, $json['series']['ventas'][1], 'Día 2 debe tener 0 en ventas (gap)');
        $this->assertEquals(0, $json['series']['saldo'][1], 'Día 2 debe tener 0 en saldo (gap)');

        // Día 3 debe tener ventas = 1000 (índice 2)
        $this->assertEquals(1000, $json['series']['ventas'][2], 'Día 3 debe tener 1000 en ventas');

        // Día 4 debe tener ceros (índice 3)
        $this->assertEquals(0, $json['series']['ventas'][3], 'Día 4 debe tener 0 en ventas (gap)');

        // Día 5 debe tener ventas = 1000 (índice 4)
        $this->assertEquals(1000, $json['series']['ventas'][4], 'Día 5 debe tener 1000 en ventas');
    }

    /**
     * 5.7 — test_rango_vacio_rendimiento_retorna_200:
     * Un rango de fechas sin datos debe retornar HTTP 200 con series vacías o en cero.
     */
    public function test_rango_vacio_rendimiento_retorna_200()
    {
        $super = User::where('email', 'super@lotto.com')->first();
        $super->assignRole('super_master');

        ExchangeRate::create([
            'rate' => 36.50,
            'base_currency' => 'USD',
            'reference_date' => now(),
            'set_by' => $super->id,
            'is_active' => true,
        ]);

        $juego = Juego::where('slug', 'lotto-activo')->first();

        $banca = Banca::create(['name' => 'Banca Empty', 'code' => 'BEMPT2', 'active' => true, 'master_id' => $this->masterIdParaSuper()]);
        $grupo = Grupo::create(['name' => 'Grupo Empty', 'code' => 'GEMPT2', 'banca_id' => $banca->id, 'active' => true]);
        $taquilla = Taquilla::create(['name' => 'T-Empty', 'code' => 'TEMPT2', 'grupo_id' => $grupo->id, 'active' => true]);

        // Crear apuesta fuera del rango de consulta
        Apuesta::create([
            'taquilla_id' => $taquilla->id,
            'juego_id' => $juego->id,
            'amount_bs' => 1000,
            'amount_usd' => 0,
            'exchange_rate_applied' => 36.50,
            'total_bs_equivalent' => 1000,
            'estado' => 'pendiente',
            'fecha_hora' => '2025-01-15 10:00:00',
        ]);

        // Consultar un rango donde no hay apuestas
        $response = $this->actingAs($super, 'sanctum')
            ->getJson('/api/v1/estadisticas/rendimiento?fecha_desde=2026-01-01&fecha_hasta=2026-01-31');

        $response->assertStatus(200);
        $json = $response->json();

        // Debe tener estructura correcta
        $this->assertArrayHasKey('labels', $json);
        $this->assertArrayHasKey('series', $json);

        // Deben haber 31 labels (enero tiene 31 días)
        $this->assertCount(31, $json['labels']);

        // Todos los valores de todas las series deben ser 0
        foreach (['ventas', 'premios', 'pagados', 'vencidos', 'devolucion', 'saldo'] as $key) {
            $this->assertCount(31, $json['series'][$key], "Serie '$key' debe tener 31 elementos");
            $suma = array_sum($json['series'][$key]);
            $this->assertEquals(0, $suma, "Serie '$key' debe sumar 0 para rango vacío");
        }
    }

    /**
     * 5.8 — test_time_series_agencia_solo_su_local:
     * El alcance por local en la serie temporal lo impone buildApuestaQuery:
     * un usuario con rol agencia solo ve las apuestas de su propio local
     * (ningún dato del local ajeno).
     */
    public function test_time_series_agencia_solo_su_local()
    {
        $super = User::where('email', 'super@lotto.com')->first();
        $super->assignRole('super_master');

        ExchangeRate::create([
            'rate' => 36.50,
            'base_currency' => 'USD',
            'reference_date' => now(),
            'set_by' => $super->id,
            'is_active' => true,
        ]);

        $juego = Juego::where('slug', 'lotto-activo')->first();

        $banca = Banca::create(['name' => 'Banca Series Local', 'code' => 'BSLOC', 'active' => true, 'master_id' => $this->masterIdParaSuper()]);
        $grupo = Grupo::create(['name' => 'Grupo Series Local', 'code' => 'GSLOC', 'banca_id' => $banca->id, 'active' => true]);

        $localPropio = Agencia::factory()->create(['name' => 'Local Series Propio', 'grupo_id' => $grupo->id, 'active' => true]);
        $localAjeno = Agencia::factory()->create(['name' => 'Local Series Ajeno', 'grupo_id' => $grupo->id, 'active' => true]);

        $taquillaPropia = Taquilla::create(['name' => 'T-Series-Propia', 'code' => 'TSRP', 'grupo_id' => $grupo->id, 'agencia_id' => $localPropio->id, 'active' => true]);
        $taquillaAjena = Taquilla::create(['name' => 'T-Series-Ajena', 'code' => 'TSRA', 'grupo_id' => $grupo->id, 'agencia_id' => $localAjeno->id, 'active' => true]);

        Apuesta::create([
            'taquilla_id' => $taquillaPropia->id,
            'juego_id' => $juego->id,
            'amount_bs' => 1000,
            'amount_usd' => 0,
            'exchange_rate_applied' => 36.50,
            'total_bs_equivalent' => 1000,
            'estado' => 'pendiente',
            'fecha_hora' => '2026-08-03 10:00:00',
        ]);
        Apuesta::create([
            'taquilla_id' => $taquillaAjena->id,
            'juego_id' => $juego->id,
            'amount_bs' => 5000,
            'amount_usd' => 0,
            'exchange_rate_applied' => 36.50,
            'total_bs_equivalent' => 5000,
            'estado' => 'pendiente',
            'fecha_hora' => '2026-08-03 10:00:00',
        ]);

        $agenciaUser = User::factory()->create([
            'agencia_id' => $localPropio->id,
        ]);
        $agenciaUser->assignRole('agencia');

        $response = $this->actingAs($agenciaUser, 'sanctum')
            ->getJson('/api/v1/estadisticas/rendimiento?fecha_desde=2026-08-01&fecha_hasta=2026-08-05');

        $response->assertStatus(200);
        $ventas = $response->json('series.ventas');

        $this->assertEquals(1000, $ventas[2], 'Día 3 debe tener solo la apuesta de su local');
        $this->assertEquals(1000.0, collect($ventas)->sum(), 'La serie no debe incluir datos del local ajeno');
    }

    // ==================================================
    // WU4 — pares de reversión en timeSeriesData (D10)
    // ==================================================

    /**
     * Venta anulada + devolución en el mismo día: la venta ya no suma y la
     * devolución no resta dos veces. Las seis claves de serie no cambian.
     */
    public function test_time_series_excluye_par_de_reversion_y_conserva_las_seis_series()
    {
        $super = User::where('email', 'super@lotto.com')->first();
        $super->assignRole('super_master');

        ExchangeRate::create([
            'rate' => 36.50,
            'base_currency' => 'USD',
            'reference_date' => now(),
            'set_by' => $super->id,
            'is_active' => true,
        ]);

        $juego = Juego::where('slug', 'lotto-activo')->first();

        $banca = Banca::create(['name' => 'Banca Reversion Series', 'code' => 'BREV01', 'active' => true, 'master_id' => $this->masterIdParaSuper()]);
        $grupo = Grupo::create(['name' => 'Grupo Reversion Series', 'code' => 'GREV01', 'banca_id' => $banca->id, 'active' => true]);
        $taquilla = Taquilla::create(['name' => 'T-Reversion-Series', 'code' => 'TREV01', 'grupo_id' => $grupo->id, 'active' => true]);

        $venta = Apuesta::create([
            'taquilla_id' => $taquilla->id,
            'juego_id' => $juego->id,
            'amount_bs' => 1000,
            'amount_usd' => 0,
            'exchange_rate_applied' => 36.50,
            'total_bs_equivalent' => 1000,
            'estado' => 'anulada',
            'fecha_hora' => '2026-08-03 10:00:00',
        ]);

        $pago = new Pago([
            'taquilla_id' => $taquilla->id,
            'apuesta_id' => $venta->id,
            'amount_bs' => 1000,
            'amount_usd' => 0,
            'exchange_rate_applied' => 36.50,
            'tipo' => 'devolucion',
            'moneda' => 'bs',
            'concepto' => 'Devolución de ticket',
            'created_by' => $super->id,
        ]);
        $pago->forceFill(['created_at' => '2026-08-03 10:03:00']);
        $pago->save();

        $response = $this->actingAs($super, 'sanctum')
            ->getJson('/api/v1/estadisticas/rendimiento?fecha_desde=2026-08-01&fecha_hasta=2026-08-05');

        $response->assertStatus(200);

        $series = $response->json('series');

        $this->assertEquals(
            ['ventas', 'premios', 'pagados', 'vencidos', 'devolucion', 'saldo'],
            array_keys($series),
            'Las seis claves de serie se conservan'
        );

        // 2026-08-03 es el índice 2 del rango 1..5.
        $this->assertEquals(0, $series['ventas'][2], 'La venta anulada no suma');
        $this->assertEquals(0, $series['devolucion'][2], 'La devolución del par no resta dos veces');
        $this->assertEquals(0, $series['saldo'][2], 'El par cierra en cero en el saldo');
    }

    /**
     * Residual documentado (design §9.7): un par venta 23:58 + devolución
     * 00:02 dentro de la MISMA ventana multi-día cierra en cero. Si cada día se
     * consulta por separado, el día 1 queda como ventana de la venta y el día 2
     * (con la devolución) ya no ve la venta en su ventana: el par cierra en -R entre
     * días. Requiere `anulada_at` + bucketing por reversión (cambio aparte).
     */
    public function test_time_series_par_cross_midnight_nets_cero_en_la_ventana()
    {
        $super = User::where('email', 'super@lotto.com')->first();
        $super->assignRole('super_master');

        ExchangeRate::create([
            'rate' => 36.50,
            'base_currency' => 'USD',
            'reference_date' => now(),
            'set_by' => $super->id,
            'is_active' => true,
        ]);

        $juego = Juego::where('slug', 'lotto-activo')->first();

        $banca = Banca::create(['name' => 'Banca Cross Mid', 'code' => 'BCMID1', 'active' => true, 'master_id' => $this->masterIdParaSuper()]);
        $grupo = Grupo::create(['name' => 'Grupo Cross Mid', 'code' => 'GCMID1', 'banca_id' => $banca->id, 'active' => true]);
        $taquilla = Taquilla::create(['name' => 'T-Cross-Mid', 'code' => 'TCMID1', 'grupo_id' => $grupo->id, 'active' => true]);

        $venta = Apuesta::create([
            'taquilla_id' => $taquilla->id,
            'juego_id' => $juego->id,
            'amount_bs' => 1000,
            'amount_usd' => 0,
            'exchange_rate_applied' => 36.50,
            'total_bs_equivalent' => 1000,
            'estado' => 'anulada',
            'fecha_hora' => '2026-08-03 23:58:00',
        ]);

        $pago = new Pago([
            'taquilla_id' => $taquilla->id,
            'apuesta_id' => $venta->id,
            'amount_bs' => 1000,
            'amount_usd' => 0,
            'exchange_rate_applied' => 36.50,
            'tipo' => 'devolucion',
            'moneda' => 'bs',
            'concepto' => 'Devolución de ticket',
            'created_by' => $super->id,
        ]);
        $pago->forceFill(['created_at' => '2026-08-04 00:02:00']);
        $pago->save();

        $response = $this->actingAs($super, 'sanctum')
            ->getJson('/api/v1/estadisticas/rendimiento?fecha_desde=2026-08-03&fecha_hasta=2026-08-04');

        $response->assertStatus(200);

        $series = $response->json('series');

        // La ventana completa (3..4) contiene la venta y la devolución: total 0.
        $this->assertEquals(0.0, (float) array_sum($series['ventas']));
        $this->assertEquals(0.0, (float) array_sum($series['devolucion']));
        $this->assertEquals(0.0, (float) array_sum($series['saldo']));
    }
}
