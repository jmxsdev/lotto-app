<?php

namespace Tests\Feature;

use App\Models\AuditEvent;
use App\Models\Banca;
use App\Models\Taquilla;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

/**
 * Auditoría de perfil de entidad: solo campos cambiados con PII redactada
 * (email/teléfono/RIF), 422 para formas de input inválidas y reglas del
 * validador de ficha; fail-closed (rollback si falla la auditoría).
 */
final class EntidadPerfilAuditoriaTest extends TestCase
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

    public function test_rif_es_opcional_para_banca_y_valida_formato_si_viene(): void
    {
        $demo = Taquilla::where('code', 'DEMO01')->firstOrFail();

        // Sin RIF: válido (no es obligatorio para crear/actualizar).
        $this->actingAs($this->bancaUser(), 'sanctum')
            ->putJson('/api/v1/entidades/banca/'.$this->banca()->id.'/perfil', [
                'contacto' => ['email' => 'ok@example.com'],
            ])
            ->assertOk();

        // Con RIF de formato inválido: 422 sobre fiscal.rif.
        $this->actingAs($this->bancaUser(), 'sanctum')
            ->putJson('/api/v1/entidades/banca/'.$this->banca()->id.'/perfil', [
                'fiscal' => ['rif' => '123'],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('rif');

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

    private function clavesOrdenadas(array $payload): array
    {
        $claves = array_keys($payload);
        sort($claves);

        return $claves;
    }
}
