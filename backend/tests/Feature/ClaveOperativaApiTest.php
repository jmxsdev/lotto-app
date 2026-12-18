<?php

namespace Tests\Feature;

use App\Models\AuditEvent;
use App\Models\Banca;
use App\Models\ClaveOperativa;
use App\Models\Grupo;
use App\Models\Taquilla;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

/**
 * Clave operativa por entidad (self-only).
 *
 * Cada entidad gestiona únicamente su propia clave. La taquilla no tiene
 * clave propia ni puede gestionarla: el cierre usa la clave de un ancestro.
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

    private function banca(): Banca
    {
        return Banca::where('code', 'BT001')->firstOrFail();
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

    private function configurarClaveBanca(string $clave = '1234'): void
    {
        $this->actingAs($this->bancaUser(), 'sanctum')
            ->putJson('/api/v1/entidades/banca/'.$this->banca()->id.'/clave-operativa', [
                'clave_nueva' => $clave,
                'reason_code' => 'business_decision',
            ])
            ->assertOk();
    }

    public function test_banca_gestiona_su_propia_clave_y_la_valida(): void
    {
        $banca = $this->banca();

        $this->configurarClaveBanca();

        $this->actingAs($this->bancaUser(), 'sanctum')
            ->getJson('/api/v1/entidades/banca/'.$banca->id.'/clave-operativa')
            ->assertOk()
            ->assertJsonPath('configurada', true)
            ->assertJsonPath('origen.tipo', 'banca');

        $this->actingAs($this->bancaUser(), 'sanctum')
            ->postJson('/api/v1/entidades/banca/'.$banca->id.'/clave-operativa/validar', [
                'clave' => '1234',
            ])
            ->assertOk()
            ->assertJsonPath('valida', true)
            ->assertJsonPath('origen.tipo', 'banca');

        $this->assertDatabaseHas('audit_events', ['action' => 'clave_operativa.updated']);
        $this->assertDatabaseHas('audit_events', ['action' => 'clave_operativa.validated']);
    }

    public function test_la_taquilla_no_puede_gestionar_su_clave(): void
    {
        $taquilla = $this->taquilla();

        $this->actingAs($this->taquillaUser(), 'sanctum')
            ->withHeaders($this->headersTaquilla())
            ->putJson('/api/v1/entidades/taquilla/'.$taquilla->id.'/clave-operativa', [
                'clave_nueva' => '1234',
                'reason_code' => 'business_decision',
            ])
            ->assertStatus(403);

        $this->assertDatabaseMissing('claves_operativas', [
            'entidad_tipo' => 'taquilla',
            'entidad_id' => $taquilla->id,
            'tipo' => 'cierre_caja',
        ]);
    }

    public function test_una_entidad_no_puede_gestionar_la_clave_de_otra(): void
    {
        $grupo = Grupo::where('code', 'GT001')->firstOrFail();

        $this->actingAs($this->bancaUser(), 'sanctum')
            ->putJson('/api/v1/entidades/grupo/'.$grupo->id.'/clave-operativa', [
                'clave_nueva' => '1234',
                'reason_code' => 'business_decision',
            ])
            ->assertStatus(403);
    }

    public function test_banca_puede_desactivar_su_propia_clave(): void
    {
        $banca = $this->banca();
        $this->configurarClaveBanca();

        $this->actingAs($this->bancaUser(), 'sanctum')
            ->patchJson('/api/v1/entidades/banca/'.$banca->id.'/clave-operativa/desactivar', [
                'reason_code' => 'business_decision',
            ])
            ->assertOk()
            ->assertJsonPath('configurada', false);

        $this->actingAs($this->bancaUser(), 'sanctum')
            ->postJson('/api/v1/entidades/banca/'.$banca->id.'/clave-operativa/validar', [
                'clave' => '1234',
            ])
            ->assertStatus(422);
    }

    public function test_reset_exige_motivo_y_audita(): void
    {
        $banca = $this->banca();
        $this->configurarClaveBanca();

        $this->actingAs($this->bancaUser(), 'sanctum')
            ->postJson('/api/v1/entidades/banca/'.$banca->id.'/clave-operativa/reset')
            ->assertStatus(422)
            ->assertJsonValidationErrors('reason_code');

        $this->assertDatabaseHas('claves_operativas', [
            'entidad_tipo' => 'banca',
            'entidad_id' => $banca->id,
            'tipo' => 'cierre_caja',
        ]);

        $this->actingAs($this->bancaUser(), 'sanctum')
            ->postJson('/api/v1/entidades/banca/'.$banca->id.'/clave-operativa/reset', [
                'reason_code' => 'security_incident',
                'reason_text' => 'Rotación de clave',
            ])
            ->assertOk()
            ->assertJsonPath('configurada', false);

        $this->assertDatabaseMissing('claves_operativas', [
            'entidad_tipo' => 'banca',
            'entidad_id' => $banca->id,
            'tipo' => 'cierre_caja',
        ]);

        $event = AuditEvent::query()->where('action', 'clave_operativa.reset')->latest('id')->firstOrFail();
        $this->assertSame('security_incident', $event->reason_code);
        $this->assertTrue($event->before['configurada']);
        $this->assertFalse($event->after['configurada']);
    }

    public function test_reset_hace_rollback_si_falla_la_auditoria(): void
    {
        $banca = $this->banca();
        $this->configurarClaveBanca();

        self::$failAudit = true;

        $this->actingAs($this->bancaUser(), 'sanctum')
            ->postJson('/api/v1/entidades/banca/'.$banca->id.'/clave-operativa/reset', [
                'reason_code' => 'business_decision',
            ])
            ->assertStatus(500);

        $this->assertDatabaseHas('claves_operativas', [
            'entidad_tipo' => 'banca',
            'entidad_id' => $banca->id,
            'tipo' => 'cierre_caja',
            'activa' => true,
        ]);
    }

    public function test_la_validacion_bloquea_tras_cinco_intentos_fallidos(): void
    {
        $banca = $this->banca();
        $this->configurarClaveBanca();

        for ($intento = 1; $intento <= 4; $intento++) {
            $this->actingAs($this->bancaUser(), 'sanctum')
                ->postJson('/api/v1/entidades/banca/'.$banca->id.'/clave-operativa/validar', [
                    'clave' => '9999',
                ])
                ->assertStatus(422);
        }

        $this->actingAs($this->bancaUser(), 'sanctum')
            ->postJson('/api/v1/entidades/banca/'.$banca->id.'/clave-operativa/validar', [
                'clave' => '9999',
            ])
            ->assertStatus(423)
            ->assertJsonStructure(['message', 'bloqueada_hasta']);

        $this->actingAs($this->bancaUser(), 'sanctum')
            ->postJson('/api/v1/entidades/banca/'.$banca->id.'/clave-operativa/validar', [
                'clave' => '1234',
            ])
            ->assertStatus(423);

        $this->assertDatabaseHas('intentos_clave_operativa', [
            'user_id' => $this->bancaUser()->id,
            'entidad_tipo' => 'banca',
            'entidad_id' => $banca->id,
            'tipo' => 'cierre_caja',
            'intentos_fallidos' => 5,
        ]);

        $this->assertDatabaseHas('audit_events', ['action' => 'clave_operativa.blocked']);
    }

    public function test_super_master_de_otro_arbol_no_puede_gestionar_la_clave_operativa_de_un_super_master_ajeno(): void
    {
        $super = User::where('email', 'super@lotto.com')->firstOrFail();
        $superAjeno = $this->superEntityFor($this->superAjenoUser());

        $this->configurarClaveEntidad('super_master', (int) $superAjeno->id, '1234');

        $clave = ClaveOperativa::query()
            ->where('entidad_tipo', 'super_master')
            ->where('entidad_id', $superAjeno->id)
            ->where('tipo', 'cierre_caja')
            ->firstOrFail();

        $hashOriginal = $clave->hash;

        $this->actingAs($super, 'sanctum')
            ->putJson('/api/v1/entidades/super_master/'.$superAjeno->id.'/clave-operativa', [
                'clave_nueva' => '9999',
                'reason_code' => 'business_decision',
            ])
            ->assertStatus(403)
            ->assertJsonPath('message', 'No tienes permiso para gestionar la clave de esta entidad.');

        $this->actingAs($super, 'sanctum')
            ->postJson('/api/v1/entidades/super_master/'.$superAjeno->id.'/clave-operativa/reset', [
                'reason_code' => 'security_incident',
            ])
            ->assertStatus(403)
            ->assertJsonPath('message', 'No tienes permiso para gestionar la clave de esta entidad.');

        $this->actingAs($super, 'sanctum')
            ->patchJson('/api/v1/entidades/super_master/'.$superAjeno->id.'/clave-operativa/desactivar', [
                'reason_code' => 'business_decision',
            ])
            ->assertStatus(403)
            ->assertJsonPath('message', 'No tienes permiso para gestionar la clave de esta entidad.');

        $this->assertDatabaseHas('claves_operativas', [
            'entidad_tipo' => 'super_master',
            'entidad_id' => $superAjeno->id,
            'tipo' => 'cierre_caja',
            'activa' => true,
        ]);
        $this->assertSame($hashOriginal, $clave->fresh()->hash);
        $this->assertDatabaseMissing('audit_events', ['action' => 'clave_operativa.updated']);
        $this->assertDatabaseMissing('audit_events', ['action' => 'clave_operativa.reset']);
        $this->assertDatabaseMissing('audit_events', ['action' => 'clave_operativa.deactivated']);
    }

    public function test_super_master_gestiona_la_clave_operativa_de_su_propio_super_master(): void
    {
        $super = User::where('email', 'super@lotto.com')->firstOrFail();
        $propio = $super->operador->entidad;

        $this->actingAs($super, 'sanctum')
            ->putJson('/api/v1/entidades/super_master/'.$propio->id.'/clave-operativa', [
                'clave_nueva' => '1234',
                'reason_code' => 'business_decision',
            ])
            ->assertOk();

        $this->assertDatabaseHas('claves_operativas', [
            'entidad_tipo' => 'super_master',
            'entidad_id' => $propio->id,
            'tipo' => 'cierre_caja',
            'activa' => true,
        ]);
    }

    /**
     * Usuario super_master de un árbol distinto al sembrado, con su entidad
     * raíz y su operador activo.
     */
    private function superAjenoUser(): User
    {
        return User::factory()->withRole('super_master')->create([
            'email' => 'super-ajeno@lotto.com',
        ]);
    }
}
