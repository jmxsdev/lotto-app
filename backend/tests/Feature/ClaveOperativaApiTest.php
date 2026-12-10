<?php

namespace Tests\Feature;

use App\Models\Taquilla;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * F3b-09 — clave operativa no heredable.
 *
 * La clave de la taquilla la define un superior; la taquilla valida contra
 * su propia clave y no puede editarla. El padre puede desactivarla.
 */
final class ClaveOperativaApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    private function bancaUser(): User
    {
        return User::where('email', 'banca@lotto.com')->firstOrFail();
    }

    private function taquillaUser(): User
    {
        return User::where('email', 'demo@lotto.com')->firstOrFail();
    }

    private function taquilla(): Taquilla
    {
        // DEMO01 es la taquilla del usuario demo y está activa con MAC.
        return Taquilla::where('code', 'DEMO01')->firstOrFail();
    }

    private function headersTaquilla(): array
    {
        return [
            'X-Device-MAC' => '00:1A:2B:3C:4D:5E',
            'X-Device-Fingerprint' => 'demo-device-001',
        ];
    }

    public function test_banca_define_la_clave_de_su_taquilla_y_la_taquilla_valida(): void
    {
        $taquilla = $this->taquilla();

        $this->actingAs($this->bancaUser(), 'sanctum')
            ->putJson("/api/v1/entidades/taquilla/{$taquilla->id}/clave-operativa", [
                'clave_nueva' => '1234',
                'reason_code' => 'business_decision',
            ])
            ->assertOk()
            ->assertJsonPath('configurada', true)
            ->assertJsonPath('origen.tipo', 'taquilla');

        $this->actingAs($this->taquillaUser(), 'sanctum')
            ->withHeaders($this->headersTaquilla())
            ->postJson("/api/v1/entidades/taquilla/{$taquilla->id}/clave-operativa/validar", [
                'clave' => '1234',
            ])
            ->assertOk()
            ->assertJsonPath('valida', true);

        $this->actingAs($this->taquillaUser(), 'sanctum')
            ->withHeaders($this->headersTaquilla())
            ->postJson("/api/v1/entidades/taquilla/{$taquilla->id}/clave-operativa/validar", [
                'clave' => '9999',
            ])
            ->assertStatus(422);

        $this->assertDatabaseHas('audit_events', ['action' => 'clave_operativa.updated']);
        $this->assertDatabaseHas('audit_events', ['action' => 'clave_operativa.validated']);
        $this->assertDatabaseHas('audit_events', ['action' => 'clave_operativa.validation_failed']);
    }

    public function test_la_taquilla_no_puede_editar_su_propia_clave(): void
    {
        $taquilla = $this->taquilla();

        $this->actingAs($this->taquillaUser(), 'sanctum')
            ->withHeaders($this->headersTaquilla())
            ->putJson("/api/v1/entidades/taquilla/{$taquilla->id}/clave-operativa", [
                'clave_nueva' => '1234',
                'reason_code' => 'business_decision',
            ])
            ->assertStatus(403);
    }

    public function test_el_padre_puede_desactivar_la_clave_de_su_taquilla(): void
    {
        $taquilla = $this->taquilla();

        $this->actingAs($this->bancaUser(), 'sanctum')
            ->putJson("/api/v1/entidades/taquilla/{$taquilla->id}/clave-operativa", [
                'clave_nueva' => '1234',
                'reason_code' => 'business_decision',
            ])
            ->assertOk();

        $this->actingAs($this->bancaUser(), 'sanctum')
            ->patchJson("/api/v1/entidades/taquilla/{$taquilla->id}/clave-operativa/desactivar", [
                'reason_code' => 'business_decision',
            ])
            ->assertOk()
            ->assertJsonPath('configurada', false);

        // Sin clave activa no se hereda de la banca: la validación falla.
        $this->actingAs($this->taquillaUser(), 'sanctum')
            ->withHeaders($this->headersTaquilla())
            ->postJson("/api/v1/entidades/taquilla/{$taquilla->id}/clave-operativa/validar", [
                'clave' => '1234',
            ])
            ->assertStatus(422);
    }
}
