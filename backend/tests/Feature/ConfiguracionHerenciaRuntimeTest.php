<?php

namespace Tests\Feature;

use App\Models\Agencia;
use App\Models\AuditEvent;
use App\Models\Banca;
use App\Models\ConfiguracionEntidad;
use App\Models\Grupo;
use App\Models\Master;
use App\Models\Taquilla;
use App\Models\User;
use App\Services\ApuestaService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Configuración heredada aplicada en runtime (ventas, vigencias y
 * anulaciones) y overrides (null borra, DELETE, restricción por nivel y
 * validación de valores); la cascada B audita cada descendiente ajustado.
 */
final class ConfiguracionHerenciaRuntimeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    private function masterUser(): User
    {
        return User::where('email', 'master@lotto.com')->firstOrFail();
    }

    private function bancaUser(): User
    {
        return User::where('email', 'banca@lotto.com')->firstOrFail();
    }

    private function masterEntidad(): Master
    {
        return $this->masterUser()->operador->entidad;
    }

    private function banca(): Banca
    {
        return Banca::where('code', 'BT001')->firstOrFail();
    }

    private function grupo(): Grupo
    {
        return Grupo::where('code', 'GT001')->firstOrFail();
    }

    private function agencia(): Agencia
    {
        return Agencia::where('code', 'LT001')->firstOrFail();
    }

    private function taquilla(): Taquilla
    {
        return Taquilla::where('code', 'TT001')->firstOrFail();
    }

    // ============================================
    // S2 — runtime: la cadena completa alimenta ventas/vigencias/anulaciones
    // ============================================

    public function test_master_restringe_monedas_de_la_taquilla_en_runtime(): void
    {
        ConfiguracionEntidad::create([
            'entidad_tipo' => 'master',
            'entidad_id' => $this->masterEntidad()->id,
            'clave' => 'monedas_permitidas',
            'valor' => ['bs' => true, 'usd' => false],
        ]);

        $monedas = app(ApuestaService::class)->getEffectiveMonedas($this->taquilla()->id);

        $this->assertTrue($monedas['bs']);
        $this->assertFalse($monedas['usd']);
    }

    public function test_master_vigencia_aplica_a_la_taquilla_en_runtime(): void
    {
        ConfiguracionEntidad::create([
            'entidad_tipo' => 'master',
            'entidad_id' => $this->masterEntidad()->id,
            'clave' => 'vigencia_premios',
            'valor' => 20,
        ]);

        $this->assertSame(
            20,
            app(ApuestaService::class)->getEffectiveVigencia($this->taquilla()->id),
        );
    }

    public function test_agencia_tiempo_heredado_por_su_taquilla_en_runtime(): void
    {
        $agencia = $this->agencia();

        ConfiguracionEntidad::create([
            'entidad_tipo' => 'agencia',
            'entidad_id' => $agencia->id,
            'clave' => 'tiempo_eliminacion',
            'valor' => 30,
        ]);

        $taquilla = Taquilla::create([
            'name' => 'Taquilla Local 30',
            'code' => 'TLT30',
            'grupo_id' => $this->grupo()->id,
            'agencia_id' => $agencia->id,
            'active' => true,
        ]);

        $this->assertSame(
            30,
            app(ApuestaService::class)->getEffectiveTiempoEliminacion($taquilla->id),
        );
    }

    public function test_default_de_tiempo_sigue_siendo_5_sin_configuracion(): void
    {
        $this->assertSame(
            5,
            app(ApuestaService::class)->getEffectiveTiempoEliminacion($this->taquilla()->id),
        );
    }

    public function test_override_de_la_banca_alimenta_el_runtime_de_la_taquilla(): void
    {
        // Las columnas legacy de configuración se retiraron: la cadena
        // canónica (`configuraciones_entidad`) es la única fuente.
        ConfiguracionEntidad::create([
            'entidad_tipo' => 'banca',
            'entidad_id' => $this->banca()->id,
            'clave' => 'vigencia_premios',
            'valor' => 60,
        ]);

        $this->assertSame(
            60,
            app(ApuestaService::class)->getEffectiveVigencia($this->taquilla()->id),
        );
    }

    // ============================================
    // S3 — null borra el override y vuelve a heredar
    // ============================================

    public function test_put_null_borra_el_override_y_vuelve_a_heredar(): void
    {
        $masterEntidad = $this->masterEntidad();
        $banca = $this->banca();

        $this->actingAs($this->masterUser(), 'sanctum')
            ->putJson("/api/v1/entidades/master/{$masterEntidad->id}/configuracion", [
                'valores' => ['vigencia_premios' => 20],
                'reason_code' => 'business_decision',
            ])
            ->assertOk();

        $this->actingAs($this->bancaUser(), 'sanctum')
            ->putJson("/api/v1/entidades/banca/{$banca->id}/configuracion", [
                'valores' => ['vigencia_premios' => 10],
                'reason_code' => 'business_decision',
            ])
            ->assertOk()
            ->assertJsonPath('efectiva.vigencia_premios.origen', 'propio');

        $response = $this->actingAs($this->bancaUser(), 'sanctum')
            ->putJson("/api/v1/entidades/banca/{$banca->id}/configuracion", [
                'valores' => ['vigencia_premios' => null],
                'reason_code' => 'business_decision',
            ]);

        $response->assertOk()
            ->assertJsonPath('efectiva.vigencia_premios.valor', 20)
            ->assertJsonPath('efectiva.vigencia_premios.origen', 'heredado');

        $this->assertDatabaseMissing('configuraciones_entidad', [
            'entidad_tipo' => 'banca',
            'entidad_id' => $banca->id,
            'clave' => 'vigencia_premios',
        ]);
    }

    // ============================================
    // S3 — DELETE elimina el override y vuelve a heredar
    // ============================================

    public function test_delete_borra_el_override_y_vuelve_a_heredar(): void
    {
        $banca = $this->banca();

        $this->actingAs($this->bancaUser(), 'sanctum')
            ->putJson("/api/v1/entidades/banca/{$banca->id}/configuracion", [
                'valores' => ['tiempo_eliminacion' => 5],
                'reason_code' => 'business_decision',
            ])
            ->assertOk()
            ->assertJsonPath('efectiva.tiempo_eliminacion.origen', 'propio');

        $response = $this->actingAs($this->bancaUser(), 'sanctum')
            ->deleteJson("/api/v1/entidades/banca/{$banca->id}/configuracion/tiempo_eliminacion", [
                'reason_code' => 'business_decision',
            ]);

        $response->assertOk()
            ->assertJsonPath('efectiva.tiempo_eliminacion.valor', null)
            ->assertJsonPath('efectiva.tiempo_eliminacion.origen', 'default');

        $this->assertDatabaseMissing('configuraciones_entidad', [
            'entidad_tipo' => 'banca',
            'entidad_id' => $banca->id,
            'clave' => 'tiempo_eliminacion',
        ]);
    }

    public function test_cascada_b_audita_cada_descendiente_afectado(): void
    {
        $master = User::where('email', 'master@lotto.com')->firstOrFail();
        $banca = Banca::where('code', 'BT001')->firstOrFail();
        ConfiguracionEntidad::create([
            'entidad_tipo' => 'banca',
            'entidad_id' => $banca->id,
            'clave' => 'vigencia_premios',
            'valor' => 30,
        ]);

        $this->actingAs($master, 'sanctum')
            ->putJson('/api/v1/entidades/master/'.$master->operador->entidad->id.'/configuracion', [
                'valores' => ['vigencia_premios' => 20],
                'reason_code' => 'business_decision',
                'reason_text' => 'Cierre de temporada',
            ])
            ->assertOk();

        $evento = AuditEvent::query()
            ->where('action', 'entity.config_updated')
            ->where('entity_type', 'banca')
            ->where('entity_id', $banca->id)
            ->latest('id')
            ->firstOrFail();

        $this->assertSame(['vigencia_premios' => 30], $evento->before);
        $this->assertSame(['vigencia_premios' => 20], $evento->after);
        $this->assertSame('business_decision', $evento->reason_code);
        $this->assertSame('Cierre de temporada', $evento->reason_text);
        $this->assertTrue((bool) ($evento->context['cascada'] ?? false));
    }

    public function test_delete_de_override_inexistente_404(): void
    {
        $response = $this->actingAs($this->bancaUser(), 'sanctum')
            ->deleteJson(
                "/api/v1/entidades/banca/{$this->banca()->id}/configuracion/tiempo_eliminacion",
                ['reason_code' => 'business_decision'],
            );

        $response->assertStatus(404);
    }

    // ============================================
    // S3 — restricción por nivel
    // ============================================

    public function test_agencia_puede_configurar_monedas(): void
    {
        // La matriz por nivel de la remediación quedó superseded: la agencia
        // configura como cualquier nivel (la herencia valida subset).
        $agencia = $this->agencia();

        $response = $this->actingAs($this->masterUser(), 'sanctum')
            ->putJson("/api/v1/entidades/agencia/{$agencia->id}/configuracion", [
                'valores' => ['monedas_permitidas' => ['bs' => true, 'usd' => false]],
                'reason_code' => 'business_decision',
            ]);

        $response->assertOk()
            ->assertJsonPath('efectiva.monedas_permitidas.origen', 'propio');

        $this->assertDatabaseHas('configuraciones_entidad', [
            'entidad_tipo' => 'agencia',
            'entidad_id' => $agencia->id,
            'clave' => 'monedas_permitidas',
        ]);
    }

    public function test_agencia_si_puede_configurar_tiempo_de_eliminacion(): void
    {
        $agencia = $this->agencia();

        $response = $this->actingAs($this->masterUser(), 'sanctum')
            ->putJson("/api/v1/entidades/agencia/{$agencia->id}/configuracion", [
                'valores' => ['tiempo_eliminacion' => 30],
                'reason_code' => 'business_decision',
            ]);

        $response->assertOk()
            ->assertJsonPath('efectiva.tiempo_eliminacion.valor', 30)
            ->assertJsonPath('efectiva.tiempo_eliminacion.origen', 'propio');
    }

    public function test_taquilla_puede_configurar_parametros_proprios(): void
    {
        $taquilla = $this->taquilla();

        $response = $this->actingAs($this->masterUser(), 'sanctum')
            ->putJson("/api/v1/entidades/taquilla/{$taquilla->id}/configuracion", [
                'valores' => ['tiempo_eliminacion' => 5],
                'reason_code' => 'business_decision',
            ]);

        $response->assertOk()
            ->assertJsonPath('efectiva.tiempo_eliminacion.valor', 5)
            ->assertJsonPath('efectiva.tiempo_eliminacion.origen', 'propio');

        $this->assertDatabaseHas('configuraciones_entidad', [
            'entidad_tipo' => 'taquilla',
            'entidad_id' => $taquilla->id,
            'clave' => 'tiempo_eliminacion',
        ]);
    }

    // ============================================
    // S3 — validación de valores
    // ============================================

    public function test_vigencia_negativa_es_422(): void
    {
        $banca = $this->banca();

        $response = $this->actingAs($this->bancaUser(), 'sanctum')
            ->putJson("/api/v1/entidades/banca/{$banca->id}/configuracion", [
                'valores' => ['vigencia_premios' => -5],
                'reason_code' => 'business_decision',
            ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors('vigencia_premios');

        $this->assertDatabaseMissing('configuraciones_entidad', [
            'entidad_tipo' => 'banca',
            'entidad_id' => $banca->id,
            'clave' => 'vigencia_premios',
        ]);
    }

    public function test_vigencia_decimal_es_422(): void
    {
        $response = $this->actingAs($this->bancaUser(), 'sanctum')
            ->putJson("/api/v1/entidades/banca/{$this->banca()->id}/configuracion", [
                'valores' => ['vigencia_premios' => 10.5],
                'reason_code' => 'business_decision',
            ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors('vigencia_premios');
    }

    public function test_tiempo_fuera_del_rango_1_a_120_es_422(): void
    {
        foreach ([0, 121] as $valor) {
            $response = $this->actingAs($this->bancaUser(), 'sanctum')
                ->putJson("/api/v1/entidades/banca/{$this->banca()->id}/configuracion", [
                    'valores' => ['tiempo_eliminacion' => $valor],
                    'reason_code' => 'business_decision',
                ]);

            $response->assertStatus(422)
                ->assertJsonValidationErrors('tiempo_eliminacion');
        }
    }

    public function test_moneda_fuera_del_subset_bs_usd_es_422(): void
    {
        $response = $this->actingAs($this->bancaUser(), 'sanctum')
            ->putJson("/api/v1/entidades/banca/{$this->banca()->id}/configuracion", [
                'valores' => ['monedas_permitidas' => ['bs' => true, 'eur' => true]],
                'reason_code' => 'business_decision',
            ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors('monedas_permitidas');
    }

    public function test_moneda_con_valor_no_booleano_es_422(): void
    {
        $response = $this->actingAs($this->bancaUser(), 'sanctum')
            ->putJson("/api/v1/entidades/banca/{$this->banca()->id}/configuracion", [
                'valores' => ['monedas_permitidas' => ['bs' => true, 'usd' => 'yes']],
                'reason_code' => 'business_decision',
            ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors('monedas_permitidas');
    }
}
