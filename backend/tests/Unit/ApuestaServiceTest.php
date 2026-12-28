<?php

namespace Tests\Unit;

use App\Models\Apuesta;
use App\Models\Banca;
use App\Models\ExchangeRate;
use App\Models\Grupo;
use App\Models\Juego;
use App\Models\JuegoLimite;
use App\Models\Taquilla;
use App\Models\User;
use App\Services\ApuestaService;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\JuegoAnimalitosSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ApuestaServiceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->seed(JuegoAnimalitosSeeder::class);
    }

    public function test_calcula_total_bs_equivalent_correctamente()
    {
        $user = User::where('email', 'super@lotto.com')->first();

        ExchangeRate::create([
            'rate' => 36.50,
            'base_currency' => 'USD',
            'reference_date' => now(),
            'set_by' => $user->id,
            'is_active' => true,
        ]);

        $service = app(ApuestaService::class);
        $total = $service->calcularTotal(1800, 50);

        $this->assertEquals(3625.00, $total);
    }

    public function test_calcula_total_solo_bs()
    {
        $user = User::where('email', 'super@lotto.com')->first();

        ExchangeRate::create([
            'rate' => 36.50,
            'base_currency' => 'USD',
            'reference_date' => now(),
            'set_by' => $user->id,
            'is_active' => true,
        ]);

        $service = app(ApuestaService::class);
        $total = $service->calcularTotal(3600, 0);

        $this->assertEquals(3600.00, $total);
    }

    public function test_calcula_total_solo_usd()
    {
        $user = User::where('email', 'super@lotto.com')->first();

        ExchangeRate::create([
            'rate' => 36.50,
            'base_currency' => 'USD',
            'reference_date' => now(),
            'set_by' => $user->id,
            'is_active' => true,
        ]);

        $service = app(ApuestaService::class);
        $total = $service->calcularTotal(0, 100);

        $this->assertEquals(3650.00, $total);
    }

    public function test_valida_costo_minimo_pasa()
    {
        $juego = Juego::where('slug', 'lotto-activo')->first();

        if (! $juego) {
            $this->markTestSkipped('Juego Animalitos no existe');
        }

        $taquilla = $this->crearTaquillaConLimite($juego, 3600);
        $service = app(ApuestaService::class);

        // Debe pasar (3625 >= 3600, límite del seeder)
        $resultado = $service->validarCostoMinimo(3625, $juego->id, $taquilla->id);
        $this->assertTrue($resultado['valid']);
        $this->assertEquals(3600, $resultado['limite_minimo']);
    }

    public function test_valida_costo_minimo_falla()
    {
        $juego = Juego::where('slug', 'lotto-activo')->first();

        if (! $juego) {
            $this->markTestSkipped('Juego Animalitos no existe');
        }

        $taquilla = $this->crearTaquillaConLimite($juego, 3600);
        $service = app(ApuestaService::class);

        // Debe fallar (3500 < 3600, límite del seeder)
        $resultado = $service->validarCostoMinimo(3500, $juego->id, $taquilla->id);
        $this->assertFalse($resultado['valid']);
        $this->assertArrayHasKey('required_min', $resultado);
        $this->assertEquals(3600, $resultado['required_min']);
    }

    private function crearTaquillaConLimite($juego, $limiteMinimo)
    {
        $banca = Banca::create(['master_id' => $this->masterAjenoId(), 'name' => 'Test', 'code' => 'TST']);
        $grupo = Grupo::create(['name' => 'Test', 'code' => 'TST', 'banca_id' => $banca->id]);
        $taquilla = Taquilla::create(['name' => 'Test', 'code' => 'TST', 'grupo_id' => $grupo->id, 'active' => true]);

        JuegoLimite::create([
            'juego_id' => $juego->id,
            'entidad_tipo' => 'banca',
            'entidad_id' => $banca->id,
            'moneda' => 'bs',
            'limite_minimo' => $limiteMinimo,
        ]);

        return $taquilla;
    }

    public function test_convierte_bs_a_usd()
    {
        $user = User::where('email', 'super@lotto.com')->first();

        ExchangeRate::create([
            'rate' => 36.50,
            'base_currency' => 'USD',
            'reference_date' => now(),
            'set_by' => $user->id,
            'is_active' => true,
        ]);

        $service = app(ApuestaService::class);
        $usd = $service->bsToUsd(3650);

        $this->assertEquals(100.00, round($usd, 2));
    }

    public function test_convierte_usd_a_bs()
    {
        $user = User::where('email', 'super@lotto.com')->first();

        ExchangeRate::create([
            'rate' => 36.50,
            'base_currency' => 'USD',
            'reference_date' => now(),
            'set_by' => $user->id,
            'is_active' => true,
        ]);

        $service = app(ApuestaService::class);
        $bs = $service->usdToBs(100);

        $this->assertEquals(3650.00, $bs);
    }

    public function test_lanza_excepcion_sin_tasa_activa()
    {
        ExchangeRate::query()->delete();

        $service = app(ApuestaService::class);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('No hay tasa activa configurada');

        $service->calcularTotal(1000, 0);
    }

    public function test_obtiene_tasa_activa_null_si_no_existe()
    {
        ExchangeRate::query()->delete();

        $service = app(ApuestaService::class);
        $tasa = $service->getTasaActiva();

        $this->assertNull($tasa);
    }

    public function test_obtiene_resumen_estadistico()
    {
        $user = User::where('email', 'super@lotto.com')->first();

        ExchangeRate::create([
            'rate' => 36.50,
            'base_currency' => 'USD',
            'reference_date' => now(),
            'set_by' => $user->id,
            'is_active' => true,
        ]);

        // Usar juego del seeder
        $juego = Juego::where('slug', 'lotto-activo')->first();

        if (! $juego) {
            $this->markTestSkipped('Juego Animalitos no existe');
        }

        $taquilla = Taquilla::factory()->create();

        Apuesta::create([
            'taquilla_id' => $taquilla->id,
            'juego_id' => $juego->id,
            'amount_bs' => 1800,
            'amount_usd' => 50,
            'exchange_rate_applied' => 36.50,
            'total_bs_equivalent' => 3625,
            'estado' => 'pendiente',
        ]);

        Apuesta::create([
            'taquilla_id' => $taquilla->id,
            'juego_id' => $juego->id,
            'amount_bs' => 0,
            'amount_usd' => 100,
            'exchange_rate_applied' => 36.50,
            'total_bs_equivalent' => 3650,
            'estado' => 'pagada',
        ]);

        $query = Apuesta::where('taquilla_id', $taquilla->id);
        $service = app(ApuestaService::class);
        $resumen = $service->obtenerResumen($query);

        $this->assertEquals(1800, $resumen['total_bs']);
        $this->assertEquals(150, $resumen['total_usd']);
        $this->assertEquals(7275, $resumen['total_bet_amount_bs']);
        $this->assertEquals(1, $resumen['pending_count']);
        $this->assertEquals(1, $resumen['pagada_count']);
    }

    // ============================================
    // Phase 2: Inheritance Resolvers Tests
    // ============================================

    public function test_get_effective_monedas_ambas_habilitadas_por_defecto()
    {
        $taquilla = Taquilla::factory()->create();

        $service = app(ApuestaService::class);
        $monedas = $service->getEffectiveMonedas($taquilla->id);

        $this->assertTrue($monedas['bs']);
        $this->assertTrue($monedas['usd']);
    }

    public function test_get_effective_monedas_banca_restringe_usd()
    {
        $banca = Banca::create([
            'master_id' => $this->masterAjenoId(),
            'name' => 'Test Banca',
            'code' => 'TBM1',
            'active' => true,
        ]);
        $this->definirConfiguracion($banca, ['monedas_permitidas' => ['bs' => true, 'usd' => false]]);

        $grupo = Grupo::create([
            'name' => 'Test Grupo',
            'code' => 'TGM1',
            'banca_id' => $banca->id,
            'active' => true,
        ]);

        $taquilla = Taquilla::create([
            'name' => 'Test Taquilla',
            'code' => 'TTM1',
            'grupo_id' => $grupo->id,
            'active' => true,
        ]);

        $service = app(ApuestaService::class);
        $monedas = $service->getEffectiveMonedas($taquilla->id);

        $this->assertTrue($monedas['bs']);
        $this->assertFalse($monedas['usd']);
    }

    public function test_get_effective_monedas_grupo_puede_ser_mas_restrictivo()
    {
        $banca = Banca::create([
            'master_id' => $this->masterAjenoId(),
            'name' => 'Test Banca 2',
            'code' => 'TBM2',
            'active' => true,
        ]);
        $this->definirConfiguracion($banca, ['monedas_permitidas' => ['bs' => true, 'usd' => true]]);

        $grupo = Grupo::create([
            'name' => 'Test Grupo 2',
            'code' => 'TGM2',
            'banca_id' => $banca->id,
            'active' => true,
        ]);
        $this->definirConfiguracion($grupo, ['monedas_permitidas' => ['bs' => true, 'usd' => false]]);

        $taquilla = Taquilla::create([
            'name' => 'Test Taquilla 2',
            'code' => 'TTM2',
            'grupo_id' => $grupo->id,
            'active' => true,
        ]);

        $service = app(ApuestaService::class);
        $monedas = $service->getEffectiveMonedas($taquilla->id);

        $this->assertTrue($monedas['bs']);
        $this->assertFalse($monedas['usd']);
    }

    public function test_get_effective_limit_cascade_taquilla_sobre_grupo()
    {
        $banca = Banca::create([
            'master_id' => $this->masterAjenoId(),
            'name' => 'Test Banca Limits',
            'code' => 'TBL1',
            'active' => true,
        ]);
        $grupo = Grupo::create([
            'name' => 'Test Grupo Limits',
            'code' => 'TGL1',
            'banca_id' => $banca->id,
            'active' => true,
        ]);
        $taquilla = Taquilla::create([
            'name' => 'Test Taquilla Limits',
            'code' => 'TTL1',
            'grupo_id' => $grupo->id,
            'active' => true,
        ]);

        $juego = Juego::where('slug', 'lotto-activo')->first();

        // Límite banca: max 200
        JuegoLimite::create([
            'juego_id' => $juego->id,
            'entidad_tipo' => 'banca',
            'entidad_id' => $banca->id,
            'moneda' => 'bs',
            'limite_minimo' => 0,
            'limite_maximo' => 200,
        ]);

        // Límite grupo: max 100
        JuegoLimite::create([
            'juego_id' => $juego->id,
            'entidad_tipo' => 'grupo',
            'entidad_id' => $grupo->id,
            'moneda' => 'bs',
            'limite_minimo' => 0,
            'limite_maximo' => 100,
        ]);

        // Límite taquilla: max 50
        JuegoLimite::create([
            'juego_id' => $juego->id,
            'entidad_tipo' => 'taquilla',
            'entidad_id' => $taquilla->id,
            'moneda' => 'bs',
            'limite_minimo' => 0,
            'limite_maximo' => 50,
        ]);

        $service = app(ApuestaService::class);
        $limite = $service->getEffectiveLimit($taquilla->id, $juego->id, 'bs');

        $this->assertEquals(50, $limite['limite_maximo']);
    }

    public function test_get_effective_limit_fallback_to_banca()
    {
        $banca = Banca::create([
            'master_id' => $this->masterAjenoId(),
            'name' => 'Test Banca Fallback',
            'code' => 'TBF1',
            'active' => true,
        ]);
        $grupo = Grupo::create([
            'name' => 'Test Grupo Fallback',
            'code' => 'TGF1',
            'banca_id' => $banca->id,
            'active' => true,
        ]);
        $taquilla = Taquilla::create([
            'name' => 'Test Taquilla Fallback',
            'code' => 'TTF1',
            'grupo_id' => $grupo->id,
            'active' => true,
        ]);

        $juego = Juego::where('slug', 'lotto-activo')->first();

        // Solo límite a nivel banca (sin grupo ni taquilla)
        JuegoLimite::create([
            'juego_id' => $juego->id,
            'entidad_tipo' => 'banca',
            'entidad_id' => $banca->id,
            'moneda' => 'bs',
            'limite_minimo' => 3600,
            'limite_maximo' => 5000,
        ]);

        $service = app(ApuestaService::class);
        $limite = $service->getEffectiveLimit($taquilla->id, $juego->id, 'bs');

        $this->assertEquals(5000, $limite['limite_maximo']);
    }

    public function test_get_effective_limit_resuelve_por_campo(): void
    {
        $banca = Banca::create([
            'master_id' => $this->masterAjenoId(),
            'name' => 'Test Banca Por Campo',
            'code' => 'TBPC1',
            'active' => true,
        ]);
        $grupo = Grupo::create([
            'name' => 'Test Grupo Por Campo',
            'code' => 'TGPC1',
            'banca_id' => $banca->id,
            'active' => true,
        ]);
        $taquilla = Taquilla::create([
            'name' => 'Test Taquilla Por Campo',
            'code' => 'TTPC1',
            'grupo_id' => $grupo->id,
            'active' => true,
        ]);

        $juego = Juego::where('slug', 'lotto-activo')->first();

        // Banca: min 3600, max 5000. Grupo: solo min 100 (max null).
        // La herencia es por campo: el max efectivo viene de la banca
        // aunque la fila del grupo (más cercana) no tenga max.
        JuegoLimite::create([
            'juego_id' => $juego->id,
            'entidad_tipo' => 'banca',
            'entidad_id' => $banca->id,
            'moneda' => 'bs',
            'limite_minimo' => 3600,
            'limite_maximo' => 5000,
        ]);
        JuegoLimite::create([
            'juego_id' => $juego->id,
            'entidad_tipo' => 'grupo',
            'entidad_id' => $grupo->id,
            'moneda' => 'bs',
            'limite_minimo' => 100,
        ]);

        $service = app(ApuestaService::class);
        $limite = $service->getEffectiveLimit($taquilla->id, $juego->id, 'bs');

        $this->assertSame(100.0, (float) $limite['limite_minimo']);
        $this->assertSame(5000.0, (float) $limite['limite_maximo']);
    }

    public function test_vigencia_taquilla_prevalece_sobre_grupo_y_banca()
    {
        $banca = Banca::create([
            'master_id' => $this->masterAjenoId(),
            'name' => 'Test Banca Vigencia',
            'code' => 'TBV1',
            'active' => true,
        ]);
        $this->definirConfiguracion($banca, ['vigencia_premios' => 60]);
        $grupo = Grupo::create([
            'name' => 'Test Grupo Vigencia',
            'code' => 'TGV1',
            'banca_id' => $banca->id,
            'active' => true,
        ]);
        $this->definirConfiguracion($grupo, ['vigencia_premios' => 45]);
        $taquilla = Taquilla::create([
            'name' => 'Test Taquilla Vigencia',
            'code' => 'TTV1',
            'grupo_id' => $grupo->id,
            'active' => true,
        ]);
        $this->definirConfiguracion($taquilla, ['vigencia_premios' => 15]);

        $service = app(ApuestaService::class);
        $vigencia = $service->getEffectiveVigencia($taquilla->id);

        $this->assertEquals(15, $vigencia);
    }

    public function test_vigencia_hereda_de_grupo_cuando_taquilla_no_configurada()
    {
        $banca = Banca::create([
            'master_id' => $this->masterAjenoId(),
            'name' => 'Test Banca Vigencia 2',
            'code' => 'TBV2',
            'active' => true,
        ]);
        $this->definirConfiguracion($banca, ['vigencia_premios' => 90]);
        $grupo = Grupo::create([
            'name' => 'Test Grupo Vigencia 2',
            'code' => 'TGV2',
            'banca_id' => $banca->id,
            'active' => true,
        ]);
        $this->definirConfiguracion($grupo, ['vigencia_premios' => 60]);
        $taquilla = Taquilla::create([
            'name' => 'Test Taquilla Vigencia 2',
            'code' => 'TTV2',
            'grupo_id' => $grupo->id,
            'active' => true,
        ]);

        $service = app(ApuestaService::class);
        $vigencia = $service->getEffectiveVigencia($taquilla->id);

        $this->assertEquals(60, $vigencia);
    }

    public function test_validar_apuesta_mixta_rechazada_si_usd_deshabilitado()
    {
        $banca = Banca::create([
            'master_id' => $this->masterAjenoId(),
            'name' => 'Test Banca Mixta',
            'code' => 'TBMX1',
            'active' => true,
        ]);
        $this->definirConfiguracion($banca, ['monedas_permitidas' => ['bs' => true, 'usd' => false]]);
        $grupo = Grupo::create([
            'name' => 'Test Grupo Mixta',
            'code' => 'TGMX1',
            'banca_id' => $banca->id,
            'active' => true,
        ]);
        $taquilla = Taquilla::create([
            'name' => 'Test Taquilla Mixta',
            'code' => 'TTMX1',
            'grupo_id' => $grupo->id,
            'active' => true,
        ]);

        $juego = Juego::where('slug', 'lotto-activo')->first();

        $service = app(ApuestaService::class);
        $result = $service->validarMonedaYLimites($taquilla->id, $juego->id, 100, 50);

        $this->assertFalse($result['valid']);
        $this->assertStringContainsString('mixtas', $result['message']);
    }

    // ============================================
    // F1d 1.11 — createApuesta: guard inactivo (REQ7)
    // ============================================

    public function test_create_apuesta_rechaza_juego_inactivo()
    {
        // REQ7: la-ricachona (active=false, sin fuente oficial) no se vende.
        $user = User::where('email', 'super@lotto.com')->first();

        ExchangeRate::create([
            'rate' => 36.50,
            'base_currency' => 'USD',
            'reference_date' => now(),
            'set_by' => $user->id,
            'is_active' => true,
        ]);

        $juego = Juego::where('slug', 'la-ricachona')->first();
        $this->assertNotNull($juego);
        $this->assertFalse($juego->active, 'la-ricachona debe estar inactiva (REQ7).');

        $taquilla = Taquilla::factory()->create();
        $service = app(ApuestaService::class);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/inactivo|disponible/i');

        $service->createApuesta([
            'juego_id' => $juego->id,
            'combinacion' => ['tipo' => 'triple_a', 'numero' => '123'],
            'amount_bs' => 10,
            'amount_usd' => 0,
        ], $taquilla->id, $user->id);
    }
}
