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
 * Validación de clave operativa auditada fail-closed (la operación falla si
 * la evidencia no se escribe) y fixture E2E: la clave de cierre vive en el
 * ancestro más cercano de la taquilla, no en la taquilla.
 */
final class ClaveOperativaAuditoriaTest extends TestCase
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

}
