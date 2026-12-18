<?php

namespace Tests\Feature;

use App\Models\Agencia;
use App\Models\AuditEvent;
use App\Models\Banca;
use App\Models\Grupo;
use App\Models\Taquilla;
use App\Models\User;
use App\Services\ActivacionEfectivaService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ActivacionEntidadesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    private function master(): User
    {
        $master = User::where('email', 'master@lotto.com')->first();
        $master->assignRole('master');

        return $master;
    }

    private function crearJerarquia(array $overrides = []): array
    {
        $banca = Banca::factory()->create($overrides['banca'] ?? []);
        $grupo = Grupo::factory()->create(array_merge(['banca_id' => $banca->id], $overrides['grupo'] ?? []));
        $taquilla = Taquilla::factory()->create(array_merge(['grupo_id' => $grupo->id], $overrides['taquilla'] ?? []));

        return [$banca, $grupo, $taquilla];
    }

    /**
     * Jerarquía cuya banca es administrada por el master (F2: master ya no es global).
     */
    private function crearJerarquiaDeMaster(array $overrides = []): array
    {
        $master = $this->master();

        return $this->crearJerarquia(array_merge_recursive([
            'banca' => ['master_id' => $this->masterEntityFor($master)->id],
        ], $overrides));
    }

    private function crearUsuarioTaquilla(Taquilla $taquilla): User
    {
        $user = User::factory()->create([
            'taquilla_id' => $taquilla->id,
        ]);
        $user->assignRole('taquilla');

        return $user;
    }

    /**
     * Credenciales emitidas al usuario: un login rechazado no debe sumar ninguna.
     */
    private function tokensDe(User $user): int
    {
        return DB::table('personal_access_tokens')
            ->where('tokenable_type', User::class)
            ->where('tokenable_id', $user->id)
            ->count();
    }

    private function ultimoLoginFallido(): AuditEvent
    {
        return AuditEvent::query()->where('action', 'auth.login_failed')->latest('id')->firstOrFail();
    }

    // ==================================================
    // R1 — Toggles por entidad
    // ==================================================

    public function test_toggle_banca_invierte_active()
    {
        $master = $this->master();
        $banca = Banca::factory()->create(['active' => true, 'master_id' => $this->masterEntityFor($master)->id]);

        $this->actingAs($this->master(), 'sanctum')
            ->patchJson("/api/v1/bancas/{$banca->id}/toggle", ['reason_code' => 'business_decision'])
            ->assertStatus(200)
            ->assertJsonPath('active', false);

        $this->assertDatabaseHas('bancas', ['id' => $banca->id, 'active' => false]);

        $this->actingAs($this->master(), 'sanctum')
            ->patchJson("/api/v1/bancas/{$banca->id}/toggle", ['reason_code' => 'business_decision'])
            ->assertStatus(200)
            ->assertJsonPath('active', true);

        $this->assertDatabaseHas('bancas', ['id' => $banca->id, 'active' => true]);
    }

    public function test_toggle_grupo_invierte_active()
    {
        $master = $this->master();
        $banca = Banca::factory()->create(['master_id' => $this->masterEntityFor($master)->id]);
        $grupo = Grupo::factory()->create(['banca_id' => $banca->id, 'active' => true]);

        $this->actingAs($this->master(), 'sanctum')
            ->patchJson("/api/v1/grupos/{$grupo->id}/toggle", ['reason_code' => 'business_decision'])
            ->assertStatus(200)
            ->assertJsonPath('active', false);

        $this->assertDatabaseHas('grupos', ['id' => $grupo->id, 'active' => false]);
    }

    public function test_toggle_taquilla_invierte_active()
    {
        [, , $taquilla] = $this->crearJerarquiaDeMaster(['taquilla' => ['active' => true]]);

        $this->actingAs($this->master(), 'sanctum')
            ->patchJson("/api/v1/taquillas/{$taquilla->id}/toggle", ['reason_code' => 'business_decision'])
            ->assertStatus(200)
            ->assertJsonPath('active', false);

        $this->assertDatabaseHas('taquillas', ['id' => $taquilla->id, 'active' => false]);
    }

    public function test_banca_user_puede_togglear_su_propio_grupo()
    {
        $bancaUser = User::where('email', 'banca@lotto.com')->first();
        $bancaUser->assignRole('banca');

        $grupo = Grupo::factory()->create(['banca_id' => $bancaUser->banca_id, 'active' => true]);

        $this->actingAs($bancaUser, 'sanctum')
            ->patchJson("/api/v1/grupos/{$grupo->id}/toggle", ['reason_code' => 'business_decision'])
            ->assertStatus(200)
            ->assertJsonPath('active', false);
    }

    // ==================================================
    // R4 — Sin escritura en cascada
    // ==================================================

    public function test_desactivar_grupo_no_modifica_active_de_sus_taquillas()
    {
        [, $grupo, $taquilla] = $this->crearJerarquiaDeMaster([
            'grupo' => ['active' => true],
            'taquilla' => ['active' => true],
        ]);

        $this->actingAs($this->master(), 'sanctum')
            ->patchJson("/api/v1/grupos/{$grupo->id}/toggle", ['reason_code' => 'business_decision'])
            ->assertStatus(200);

        // Sin cascada: el flag propio de la agencia sigue en true
        $this->assertDatabaseHas('taquillas', ['id' => $taquilla->id, 'active' => true]);
        $this->assertDatabaseHas('grupos', ['id' => $grupo->id, 'active' => false]);
    }

    public function test_desactivar_banca_no_modifica_grupos_ni_taquillas()
    {
        [$banca, , $taquilla] = $this->crearJerarquiaDeMaster([
            'grupo' => ['active' => true],
            'taquilla' => ['active' => true],
        ]);

        $this->actingAs($this->master(), 'sanctum')
            ->patchJson("/api/v1/bancas/{$banca->id}/toggle", ['reason_code' => 'business_decision'])
            ->assertStatus(200);

        $this->assertDatabaseHas('bancas', ['id' => $banca->id, 'active' => false]);
        $this->assertDatabaseHas('grupos', ['id' => $taquilla->grupo_id, 'active' => true]);
        $this->assertDatabaseHas('taquillas', ['id' => $taquilla->id, 'active' => true]);
    }

    // ==================================================
    // R2 — Bloqueo en VerifyMac por ancestros inactivos
    // ==================================================

    public function test_verify_mac_bloquea_cuando_grupo_inactivo()
    {
        [, , $taquilla] = $this->crearJerarquia([
            'grupo' => ['active' => false],
            'taquilla' => [
                'active' => true,
                'mac_address' => 'AA:BB:CC:DD:EE:FF',
                'device_fingerprint' => 'fp-001',
            ],
        ]);
        $user = $this->crearUsuarioTaquilla($taquilla);

        $response = $this->withHeaders([
            'X-Device-MAC' => 'AA:BB:CC:DD:EE:FF',
            'X-Device-Fingerprint' => 'fp-001',
        ])->actingAs($user, 'sanctum')->getJson('/api/v1/apuestas');

        $response->assertStatus(403)
            ->assertJsonPath('message', 'La taquilla está pausada porque su grupo está desactivado.');

        // El flag propio de la taquilla no se tocó
        $this->assertDatabaseHas('taquillas', ['id' => $taquilla->id, 'active' => true]);
    }

    public function test_verify_mac_bloquea_cuando_banca_inactiva()
    {
        [, , $taquilla] = $this->crearJerarquia([
            'banca' => ['active' => false],
            'taquilla' => [
                'active' => true,
                'mac_address' => 'AA:BB:CC:DD:EE:FF',
                'device_fingerprint' => 'fp-001',
            ],
        ]);
        $user = $this->crearUsuarioTaquilla($taquilla);

        $response = $this->withHeaders([
            'X-Device-MAC' => 'AA:BB:CC:DD:EE:FF',
            'X-Device-Fingerprint' => 'fp-001',
        ])->actingAs($user, 'sanctum')->getJson('/api/v1/apuestas');

        $response->assertStatus(403)
            ->assertJsonPath('message', 'La taquilla está pausada porque su banca está desactivada.');
    }

    public function test_verify_mac_bloquea_con_flag_propio_inactivo()
    {
        [, , $taquilla] = $this->crearJerarquia(['taquilla' => ['active' => false]]);
        $user = $this->crearUsuarioTaquilla($taquilla);

        $response = $this->withHeaders(['X-Device-MAC' => 'AA:BB:CC:DD:EE:FF'])
            ->actingAs($user, 'sanctum')->getJson('/api/v1/apuestas');

        $response->assertStatus(403)
            ->assertJsonPath('message', 'La taquilla está desactivada.');
    }

    public function test_verify_mac_bloquea_cuando_local_inactivo()
    {
        [$banca, $grupo, $taquilla] = $this->crearJerarquia([
            'grupo' => ['active' => true],
            'taquilla' => [
                'active' => true,
                'mac_address' => 'AA:BB:CC:DD:EE:FF',
                'device_fingerprint' => 'fp-001',
            ],
        ]);
        // Local (agencia) inactivo entre taquilla y grupo
        $agencia = Agencia::factory()->create([
            'grupo_id' => $grupo->id,
            'active' => false,
        ]);
        $taquilla->update(['agencia_id' => $agencia->id]);

        $user = $this->crearUsuarioTaquilla($taquilla);

        $response = $this->withHeaders([
            'X-Device-MAC' => 'AA:BB:CC:DD:EE:FF',
            'X-Device-Fingerprint' => 'fp-001',
        ])->actingAs($user, 'sanctum')->getJson('/api/v1/apuestas');

        $response->assertStatus(403)
            ->assertJsonPath('message', 'La taquilla está pausada porque su local está desactivado.');

        // Sin cascada: ni la taquilla ni el grupo se tocaron
        $this->assertDatabaseHas('taquillas', ['id' => $taquilla->id, 'active' => true]);
        $this->assertDatabaseHas('grupos', ['id' => $grupo->id, 'active' => true]);
        $this->assertDatabaseHas('bancas', ['id' => $banca->id, 'active' => true]);
    }

    public function test_desactivar_local_pausa_sus_taquillas_sin_cascada()
    {
        [$banca, $grupo, $taquilla] = $this->crearJerarquia([
            'grupo' => ['active' => true],
            'taquilla' => ['active' => true],
        ]);
        $agencia = Agencia::factory()->create([
            'grupo_id' => $grupo->id,
            'active' => true,
        ]);
        $taquilla->update(['agencia_id' => $agencia->id]);

        // Desactivar el local
        $agencia->update(['active' => false]);

        // Sin cascada: el flag propio de la taquilla sigue en true,
        // pero la activación efectiva la pausa (causa 'agencia').
        $this->assertDatabaseHas('taquillas', ['id' => $taquilla->id, 'active' => true]);

        $estado = app(ActivacionEfectivaService::class)->estadoTaquilla($taquilla->fresh());
        $this->assertFalse($estado['active']);
        $this->assertEquals('agencia', $estado['causa']);
    }

    // ==================================================
    // R5 — Reactivación instantánea sin re-activación MAC
    // ==================================================

    public function test_reactivar_grupo_restaura_sin_reactivacion()
    {
        [, $grupo, $taquilla] = $this->crearJerarquiaDeMaster([
            'grupo' => ['active' => true],
            'taquilla' => [
                'active' => true,
                'mac_address' => 'AA:BB:CC:DD:EE:FF',
                'device_fingerprint' => 'fp-001',
            ],
        ]);
        $user = $this->crearUsuarioTaquilla($taquilla);
        $headers = ['X-Device-MAC' => 'AA:BB:CC:DD:EE:FF', 'X-Device-Fingerprint' => 'fp-001'];

        // Desactivar grupo → la agencia queda bloqueada
        $this->actingAs($this->master(), 'sanctum')
            ->patchJson("/api/v1/grupos/{$grupo->id}/toggle", ['reason_code' => 'business_decision'])->assertStatus(200);

        $this->withHeaders($headers)->actingAs($user, 'sanctum')
            ->getJson('/api/v1/apuestas')->assertStatus(403);

        // Reactivar grupo → opera de inmediato sin re-activación
        $this->actingAs($this->master(), 'sanctum')
            ->patchJson("/api/v1/grupos/{$grupo->id}/toggle", ['reason_code' => 'business_decision'])->assertStatus(200);

        $this->withHeaders($headers)->actingAs($user, 'sanctum')
            ->getJson('/api/v1/apuestas')->assertStatus(200);

        // MAC y huella permanecieron intactos
        $this->assertDatabaseHas('taquillas', [
            'id' => $taquilla->id,
            'active' => true,
            'mac_address' => 'AA:BB:CC:DD:EE:FF',
            'device_fingerprint' => 'fp-001',
        ]);
    }

    // ==================================================
    // R3 — Bloqueo en login
    // ==================================================

    public function test_login_bloqueado_para_taquilla_de_grupo_inactivo()
    {
        [, , $taquilla] = $this->crearJerarquia([
            'grupo' => ['active' => false],
            'taquilla' => [
                'active' => true,
                'mac_address' => 'AA:BB:CC:DD:EE:FF',
                'device_fingerprint' => 'fp-001',
            ],
        ]);
        $user = User::factory()->create([
            'taquilla_id' => $taquilla->id,
            'email' => 'taq-cadena@test.com',
            'password' => bcrypt('password'),
        ]);
        $user->assignRole('taquilla');

        $response = $this->withHeaders(['X-Device-Fingerprint' => 'fp-001'])
            ->postJson('/api/v1/login', [
                'email' => 'taq-cadena@test.com',
                'password' => 'password',
            ]);

        $response->assertStatus(403)
            ->assertJsonPath('message', 'Tu cuenta está pausada porque su grupo está desactivado.');
    }

    public function test_login_bloqueado_para_usuario_banca_inactiva()
    {
        $banca = Banca::factory()->create(['active' => false]);
        $user = User::factory()->create([
            'banca_id' => $banca->id,
            'email' => 'banca-cadena@test.com',
            'password' => bcrypt('password'),
        ]);
        $user->assignRole('banca');

        $response = $this->postJson('/api/v1/login', [
            'email' => 'banca-cadena@test.com',
            'password' => 'password',
        ]);

        $response->assertStatus(403)
            ->assertJsonPath('message', 'Tu cuenta está pausada porque su banca está desactivada.');
    }

    public function test_login_bloqueado_para_usuario_grupo_con_banca_inactiva()
    {
        $banca = Banca::factory()->create(['active' => false]);
        $grupo = Grupo::factory()->create(['banca_id' => $banca->id, 'active' => true]);
        $user = User::factory()->create([
            'grupo_id' => $grupo->id,
            'banca_id' => $banca->id,
            'email' => 'grupo-cadena@test.com',
            'password' => bcrypt('password'),
        ]);
        $user->assignRole('grupo');

        $tokensAntes = $this->tokensDe($user);

        $response = $this->withHeaders(['X-Panel' => 'true'])
            ->postJson('/api/v1/login', [
                'email' => 'grupo-cadena@test.com',
                'password' => 'password',
            ]);

        $response->assertStatus(403)
            ->assertJsonPath('message', 'Tu cuenta está pausada porque su banca está desactivada.')
            ->assertJsonMissingPath('token');

        $evento = $this->ultimoLoginFallido();
        $this->assertSame('chain_inactive', $evento->context['failure_reason']);
        $this->assertSame('banca', $evento->context['chain_cause']);
        $this->assertSame(
            'Tu cuenta está pausada porque su banca está desactivada.',
            $evento->context['chain_message'],
        );

        // El rechazo no emite credencial: el usuario sigue con las mismas filas
        $this->assertSame($tokensAntes, $this->tokensDe($user));
    }

    public function test_login_bloqueado_para_taquilla_con_banca_inactiva()
    {
        [, , $taquilla] = $this->crearJerarquia([
            'banca' => ['active' => false],
            'grupo' => ['active' => true],
            'taquilla' => [
                'active' => true,
                'mac_address' => 'AA:BB:CC:DD:EE:FF',
                'device_fingerprint' => 'fp-001',
            ],
        ]);
        $user = User::factory()->create([
            'taquilla_id' => $taquilla->id,
            'email' => 'taq-banca-inactiva@test.com',
            'password' => bcrypt('password'),
        ]);
        $user->assignRole('taquilla');

        $tokensAntes = $this->tokensDe($user);

        $response = $this->withHeaders(['X-Device-Fingerprint' => 'fp-001'])
            ->postJson('/api/v1/login', [
                'email' => 'taq-banca-inactiva@test.com',
                'password' => 'password',
            ]);

        $response->assertStatus(403)
            ->assertJsonPath('message', 'Tu cuenta está pausada porque su banca está desactivada.')
            ->assertJsonMissingPath('token');

        $evento = $this->ultimoLoginFallido();
        $this->assertSame('chain_inactive', $evento->context['failure_reason']);
        $this->assertSame('banca', $evento->context['chain_cause']);
        $this->assertSame(
            'Tu cuenta está pausada porque su banca está desactivada.',
            $evento->context['chain_message'],
        );

        // El rechazo no emite credencial: el usuario sigue con las mismas filas
        $this->assertSame($tokensAntes, $this->tokensDe($user));
    }

    public function test_login_master_no_se_ve_afectado_por_cadena()
    {
        $response = $this->withHeaders(['X-Panel' => 'true'])
            ->postJson('/api/v1/login', [
                'email' => 'master@lotto.com',
                'password' => 'password',
            ]);

        $response->assertStatus(200)->assertJsonPath('role', 'master');
    }

    // ==================================================
    // R6 + authz — Flujo de activación intacto y permisos
    // ==================================================

    public function test_activacion_por_codigo_sigue_funcionando_con_cadena_activa()
    {
        [, , $taquilla] = $this->crearJerarquia([
            'taquilla' => [
                'active' => false,
                'activation_code' => 'CADENA01',
                'mac_address' => null,
                'device_fingerprint' => null,
            ],
        ]);

        $response = $this->postJson('/api/v1/activar', [
            'activation_code' => 'CADENA01',
            'mac_address' => 'AA:BB:CC:DD:EE:FF',
            'device_fingerprint' => 'fp-act-001',
        ]);

        $response->assertStatus(200)->assertJsonPath('success', true);
        $this->assertDatabaseHas('taquillas', ['id' => $taquilla->id, 'active' => true]);
    }

    public function test_taquilla_no_puede_togglear_banca()
    {
        [, , $taquilla] = $this->crearJerarquia([
            'taquilla' => [
                'active' => true,
                'mac_address' => 'AA:BB:CC:DD:EE:FF',
                'device_fingerprint' => 'fp-001',
            ],
        ]);
        $user = $this->crearUsuarioTaquilla($taquilla);
        $banca = $taquilla->grupo->banca;

        $this->withHeaders(['X-Device-MAC' => 'AA:BB:CC:DD:EE:FF', 'X-Device-Fingerprint' => 'fp-001'])
            ->actingAs($user, 'sanctum')
            ->patchJson("/api/v1/bancas/{$banca->id}/toggle")
            ->assertStatus(403);
    }

    public function test_grupo_no_puede_togglear_grupos_de_otra_banca()
    {
        $grupoUser = User::where('email', 'grupo@lotto.com')->first();
        $grupoUser->assignRole('grupo');

        $otroGrupo = Grupo::factory()->create(['active' => true]);

        $this->actingAs($grupoUser, 'sanctum')
            ->patchJson("/api/v1/grupos/{$otroGrupo->id}/toggle")
            ->assertStatus(403);
    }

    public function test_grupo_user_puede_togglear_sus_propias_taquillas()
    {
        $grupoUser = User::where('email', 'grupo@lotto.com')->first();
        $grupoUser->assignRole('grupo');

        $taquilla = Taquilla::factory()->create([
            'grupo_id' => $grupoUser->grupo_id,
            'active' => true,
        ]);

        $this->actingAs($grupoUser, 'sanctum')
            ->patchJson("/api/v1/taquillas/{$taquilla->id}/toggle", ['reason_code' => 'business_decision'])
            ->assertStatus(200)
            ->assertJsonPath('active', false);
    }
}
