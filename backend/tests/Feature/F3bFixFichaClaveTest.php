<?php

namespace Tests\Feature;

use App\Models\AuditEvent;
use App\Models\Banca;
use App\Models\ClaveOperativa;
use App\Models\Grupo;
use App\Models\Taquilla;
use App\Models\User;
use App\Services\CierreService;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\E2eSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use RuntimeException;
use Tests\TestCase;

/**
 * F3b fixes — ficha y clave operativa (S5, S6).
 *
 * - PII: el evento de perfil audita SOLO campos cambiados y redacta
 *   email/teléfono/RIF; sin cambios no hay evento.
 * - Forma de input anidado: 422, nunca 500.
 * - Reglas de ficha del diseño: longitudes, caracteres, requeridos por tipo.
 * - Validación de clave operativa auditada fail-closed.
 * - E2eSeeder: clave operativa del ancestro (R7) para el re-cierre E2E.
 */
final class F3bFixFichaClaveTest extends TestCase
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

    private function banca(): Banca
    {
        return Banca::where('code', 'BT001')->firstOrFail();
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

    public function test_auditoria_de_perfil_redacta_pii_y_solo_campos_cambiados(): void
    {
        $banca = $this->banca();

        // Primer PUT: cambia email, teléfono y RIF desde valores vacíos.
        $this->actingAs($this->bancaUser(), 'sanctum')
            ->putJson("/api/v1/entidades/banca/{$banca->id}/perfil", [
                'contacto' => [
                    'email' => 'nueva@example.com',
                    'telefono' => '0414-9876543',
                ],
                'fiscal' => ['rif' => 'J-12345678-9'],
            ])
            ->assertOk();

        $evento = AuditEvent::where('action', 'entity.profile_updated')->latest('id')->firstOrFail();

        $clavesBefore = array_keys($evento->before);
        sort($clavesBefore);
        $this->assertSame(['email', 'rif', 'telefono'], $clavesBefore);
        $this->assertSame($clavesBefore, $this->clavesOrdenadas($evento->after));

        // PII enmascarada, nunca en claro.
        $this->assertSame('n***@example.com', $evento->after['email']);
        $this->assertSame('***-***-6543', $evento->after['telefono']);
        $this->assertSame('J-********-9', $evento->after['rif']);

        // Segundo PUT: solo cambia el email → el evento audita solo ese campo.
        $this->actingAs($this->bancaUser(), 'sanctum')
            ->putJson("/api/v1/entidades/banca/{$banca->id}/perfil", [
                'contacto' => [
                    'email' => 'otra@example.com',
                    'telefono' => '0414-9876543',
                ],
                'fiscal' => ['rif' => 'J-12345678-9'],
            ])
            ->assertOk();

        $segundo = AuditEvent::where('action', 'entity.profile_updated')->latest('id')->firstOrFail();
        $this->assertSame(['email'], array_keys($segundo->before));
        $this->assertSame(['email'], array_keys($segundo->after));
        $this->assertSame('n***@example.com', $segundo->before['email']);
        $this->assertSame('o***@example.com', $segundo->after['email']);
    }

    public function test_auditoria_de_perfil_no_emite_evento_sin_cambios(): void
    {
        $banca = $this->banca();
        $payload = [
            'contacto' => ['email' => 'misma@example.com', 'telefono' => '0414-1111111'],
            'fiscal' => ['rif' => 'J-12345678-9'],
        ];

        $this->actingAs($this->bancaUser(), 'sanctum')
            ->putJson("/api/v1/entidades/banca/{$banca->id}/perfil", $payload)
            ->assertOk();

        $total = AuditEvent::where('action', 'entity.profile_updated')->count();

        $this->actingAs($this->bancaUser(), 'sanctum')
            ->putJson("/api/v1/entidades/banca/{$banca->id}/perfil", $payload)
            ->assertOk();

        $this->assertSame($total, AuditEvent::where('action', 'entity.profile_updated')->count());
    }

    public function test_campos_anidados_con_forma_invalida_dan_422_y_no_guardan(): void
    {
        $banca = $this->banca();

        $this->actingAs($this->bancaUser(), 'sanctum')
            ->putJson("/api/v1/entidades/banca/{$banca->id}/perfil", [
                'contacto' => [
                    'email' => 'ok@example.com',
                    'direccion' => ['calle' => 'Av. 1'],
                ],
                'fiscal' => ['rif' => 'J-12345678-9'],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('contacto.direccion');

        $this->assertDatabaseMissing('perfiles_entidad', [
            'entidad_tipo' => 'banca',
            'entidad_id' => $banca->id,
        ]);
        $this->assertNull($banca->fresh()->email);
    }

    public function test_longitudes_y_caracteres_de_la_ficha_dan_422(): void
    {
        $banca = $this->banca();

        $this->actingAs($this->bancaUser(), 'sanctum')
            ->putJson("/api/v1/entidades/banca/{$banca->id}/perfil", [
                'contacto' => ['email' => 'ok@example.com', 'direccion' => str_repeat('x', 300)],
                'fiscal' => ['rif' => 'J-12345678-9'],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('direccion');

        $this->actingAs($this->bancaUser(), 'sanctum')
            ->putJson("/api/v1/entidades/banca/{$banca->id}/perfil", [
                'contacto' => ['email' => 'ok@example.com', 'estado' => "Zulia\x00"],
                'fiscal' => ['rif' => 'J-12345678-9'],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('estado');
    }

    public function test_rif_es_requerido_para_banca_pero_no_para_taquilla(): void
    {
        $demo = Taquilla::where('code', 'DEMO01')->firstOrFail();

        $this->actingAs($this->bancaUser(), 'sanctum')
            ->putJson('/api/v1/entidades/banca/'.$this->banca()->id.'/perfil', [
                'contacto' => ['email' => 'ok@example.com'],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('fiscal.rif');

        $this->actingAs($this->bancaUser(), 'sanctum')
            ->putJson('/api/v1/entidades/taquilla/'.$demo->id.'/perfil', [
                'contacto' => ['email' => 'demo@example.com'],
            ])
            ->assertOk()
            ->assertJsonPath('perfil.contacto.email', 'demo@example.com');
    }

    public function test_actualizacion_de_perfil_hace_rollback_si_falla_la_auditoria(): void
    {
        $banca = $this->banca();

        self::$failAudit = true;

        $this->actingAs($this->bancaUser(), 'sanctum')
            ->putJson("/api/v1/entidades/banca/{$banca->id}/perfil", [
                'contacto' => ['email' => 'nueva@example.com'],
                'fiscal' => ['rif' => 'J-12345678-9'],
            ])
            ->assertStatus(500);

        $this->assertDatabaseMissing('perfiles_entidad', [
            'entidad_tipo' => 'banca',
            'entidad_id' => $banca->id,
        ]);
    }

    public function test_validacion_de_clave_responde_500_si_falla_la_auditoria(): void
    {
        $banca = $this->banca();
        $this->configurarClaveBanca();

        self::$failAudit = true;

        $this->actingAs($this->bancaUser(), 'sanctum')
            ->postJson('/api/v1/entidades/banca/'.$banca->id.'/clave-operativa/validar', [
                'clave' => '1234',
            ])
            ->assertStatus(500);

        $this->assertDatabaseMissing('audit_events', ['action' => 'clave_operativa.validated']);
    }

    public function test_validacion_fallida_responde_500_si_falla_la_auditoria(): void
    {
        $banca = $this->banca();
        $this->configurarClaveBanca();

        self::$failAudit = true;

        $this->actingAs($this->bancaUser(), 'sanctum')
            ->postJson('/api/v1/entidades/banca/'.$banca->id.'/clave-operativa/validar', [
                'clave' => '9999',
            ])
            ->assertStatus(500);

        // El intento fallido queda registrado: la evidencia de negocio no se
        // pierde aunque la auditoría falle.
        $this->assertDatabaseHas('intentos_clave_operativa', [
            'user_id' => $this->bancaUser()->id,
            'entidad_tipo' => 'banca',
            'entidad_id' => $banca->id,
            'tipo' => 'cierre_caja',
            'intentos_fallidos' => 1,
        ]);
        $this->assertDatabaseMissing('audit_events', ['action' => 'clave_operativa.validation_failed']);
    }

    public function test_e2e_seeder_crea_la_clave_operativa_del_ancestro(): void
    {
        $this->seed(E2eSeeder::class);

        $grupo = Grupo::firstOrFail();
        $taquilla = Taquilla::where('code', 'E2E01')->firstOrFail();
        $usuario = User::where('email', 'e2e@lotto.com')->firstOrFail();
        $clave = (string) env('E2E_CIERRE_CLAVE', '123456');

        $operativa = ClaveOperativa::where('entidad_tipo', 'banca')
            ->where('entidad_id', $grupo->banca_id)
            ->where('tipo', 'cierre_caja')
            ->first();

        $this->assertNotNull($operativa);
        $this->assertTrue($operativa->activa);
        $this->assertTrue(Hash::check($clave, $operativa->hash));

        // La taquilla no tiene clave propia (R7).
        $this->assertDatabaseMissing('claves_operativas', [
            'entidad_tipo' => 'taquilla',
            'entidad_id' => $taquilla->id,
            'tipo' => 'cierre_caja',
        ]);

        // El re-cierre E2E valida contra la clave del ancestro.
        $resultado = app(CierreService::class)->validarClaveCierre($taquilla->id, $clave, $usuario);

        $this->assertSame(
            ['valida' => true, 'origen' => ['tipo' => 'banca', 'id' => (int) $grupo->banca_id]],
            $resultado,
        );
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<int, string>
     */
    private function clavesOrdenadas(array $payload): array
    {
        $claves = array_keys($payload);
        sort($claves);

        return $claves;
    }
}
