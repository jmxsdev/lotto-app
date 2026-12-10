<?php

namespace Tests\Feature;

use App\Models\AuditEvent;
use App\Models\Taquilla;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

/**
 * F3b-09 — clave operativa no heredable.
 *
 * La clave pertenece a la entidad que la usa; un ancestro con
 * `manage_clave_cierre` la define y la puede resetear/desactivar. Cada
 * entidad puede gestionar su propia clave. La validación tiene intentos y
 * lockout por usuario + entidad.
 */
final class ClaveOperativaApiTest extends TestCase
{
    use RefreshDatabase;

    private static bool $failAudit = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);

        AuditEvent::creating(static function (): void {
            if (self::$failAudit) {
                throw new RuntimeException('forced audit insert failure');
            }
        });
    }

    protected function tearDown(): void
    {
        self::$failAudit = false;

        parent::tearDown();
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

    private function configurarClaveBanca(Taquilla $taquilla, string $clave = '1234'): void
    {
        $this->actingAs($this->bancaUser(), 'sanctum')
            ->putJson("/api/v1/entidades/taquilla/{$taquilla->id}/clave-operativa", [
                'clave_nueva' => $clave,
                'reason_code' => 'business_decision',
            ])
            ->assertOk();
    }

    public function test_banca_define_la_clave_de_su_taquilla_y_la_taquilla_valida(): void
    {
        $taquilla = $this->taquilla();

        $this->configurarClaveBanca($taquilla);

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

    public function test_cada_entidad_puede_gestionar_su_propia_clave(): void
    {
        $taquilla = $this->taquilla();

        $this->actingAs($this->taquillaUser(), 'sanctum')
            ->withHeaders($this->headersTaquilla())
            ->putJson("/api/v1/entidades/taquilla/{$taquilla->id}/clave-operativa", [
                'clave_nueva' => '1234',
                'reason_code' => 'business_decision',
            ])
            ->assertOk()
            ->assertJsonPath('configurada', true);
    }

    public function test_la_taquilla_no_puede_editar_la_clave_de_otra_taquilla(): void
    {
        $otra = Taquilla::create([
            'name' => 'Taquilla Ajena Clave',
            'code' => 'TTCK99',
            'grupo_id' => $this->taquilla()->grupo_id,
            'active' => true,
        ]);

        $this->actingAs($this->taquillaUser(), 'sanctum')
            ->withHeaders($this->headersTaquilla())
            ->putJson("/api/v1/entidades/taquilla/{$otra->id}/clave-operativa", [
                'clave_nueva' => '1234',
                'reason_code' => 'business_decision',
            ])
            ->assertStatus(403);
    }

    public function test_el_padre_puede_desactivar_la_clave_de_su_taquilla(): void
    {
        $taquilla = $this->taquilla();

        $this->configurarClaveBanca($taquilla);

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

    public function test_reset_exige_motivo_y_audita(): void
    {
        $taquilla = $this->taquilla();
        $this->configurarClaveBanca($taquilla);

        // Sin motivo → 422 y la clave sigue.
        $this->actingAs($this->bancaUser(), 'sanctum')
            ->postJson("/api/v1/entidades/taquilla/{$taquilla->id}/clave-operativa/reset")
            ->assertStatus(422)
            ->assertJsonValidationErrors('reason_code');

        $this->assertDatabaseHas('claves_operativas', [
            'entidad_tipo' => 'taquilla',
            'entidad_id' => $taquilla->id,
            'tipo' => 'cierre_caja',
        ]);

        $this->actingAs($this->bancaUser(), 'sanctum')
            ->postJson("/api/v1/entidades/taquilla/{$taquilla->id}/clave-operativa/reset", [
                'reason_code' => 'security_incident',
                'reason_text' => 'Rotación de clave',
            ])
            ->assertOk()
            ->assertJsonPath('configurada', false);

        $this->assertDatabaseMissing('claves_operativas', [
            'entidad_tipo' => 'taquilla',
            'entidad_id' => $taquilla->id,
            'tipo' => 'cierre_caja',
        ]);

        $event = AuditEvent::query()->where('action', 'clave_operativa.reset')->latest('id')->firstOrFail();
        $this->assertSame('security_incident', $event->reason_code);
        $this->assertTrue($event->before['configurada']);
        $this->assertFalse($event->after['configurada']);
    }

    public function test_reset_hace_rollback_si_falla_la_auditoria(): void
    {
        $taquilla = $this->taquilla();
        $this->configurarClaveBanca($taquilla);

        self::$failAudit = true;

        $this->actingAs($this->bancaUser(), 'sanctum')
            ->postJson("/api/v1/entidades/taquilla/{$taquilla->id}/clave-operativa/reset", [
                'reason_code' => 'business_decision',
            ])
            ->assertStatus(500);

        $this->assertDatabaseHas('claves_operativas', [
            'entidad_tipo' => 'taquilla',
            'entidad_id' => $taquilla->id,
            'tipo' => 'cierre_caja',
            'activa' => true,
        ]);
    }

    public function test_la_validacion_bloquea_tras_cinco_intentos_fallidos(): void
    {
        $taquilla = $this->taquilla();
        $this->configurarClaveBanca($taquilla);

        for ($intento = 1; $intento <= 4; $intento++) {
            $this->actingAs($this->taquillaUser(), 'sanctum')
                ->withHeaders($this->headersTaquilla())
                ->postJson("/api/v1/entidades/taquilla/{$taquilla->id}/clave-operativa/validar", [
                    'clave' => '9999',
                ])
                ->assertStatus(422);
        }

        // Quinto fallo → lockout.
        $this->actingAs($this->taquillaUser(), 'sanctum')
            ->withHeaders($this->headersTaquilla())
            ->postJson("/api/v1/entidades/taquilla/{$taquilla->id}/clave-operativa/validar", [
                'clave' => '9999',
            ])
            ->assertStatus(423)
            ->assertJsonStructure(['message', 'bloqueada_hasta']);

        // Bloqueado incluso con la clave correcta.
        $this->actingAs($this->taquillaUser(), 'sanctum')
            ->withHeaders($this->headersTaquilla())
            ->postJson("/api/v1/entidades/taquilla/{$taquilla->id}/clave-operativa/validar", [
                'clave' => '1234',
            ])
            ->assertStatus(423);

        $this->assertDatabaseHas('intentos_clave_operativa', [
            'user_id' => $this->taquillaUser()->id,
            'entidad_tipo' => 'taquilla',
            'entidad_id' => $taquilla->id,
            'tipo' => 'cierre_caja',
            'intentos_fallidos' => 5,
        ]);

        $this->assertDatabaseHas('audit_events', ['action' => 'clave_operativa.blocked']);
    }
}
