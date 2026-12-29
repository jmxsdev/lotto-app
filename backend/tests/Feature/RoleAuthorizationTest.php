<?php

namespace Tests\Feature;

use App\Models\Agencia;
use App\Models\Banca;
use App\Models\Grupo;
use App\Models\Juego;
use App\Models\JuegoLimite;
use App\Models\Taquilla;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RoleAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    public function test_taquilla_cannot_list_users_but_master_can_list_su_banca()
    {
        $taquillaUser = User::factory()->create();
        $taquillaUser->assignRole('taquilla');

        $response = $this->actingAs($taquillaUser, 'sanctum')
            ->getJson('/api/v1/users');

        $response->assertStatus(403);

        $master = User::where('email', 'master@lotto.com')->first();
        $master->assignRole('master');
        // F2: el master administra la banca sembrada y ve solo sus usuarios
        Banca::where('code', 'BT001')->update(['master_id' => $this->masterEntityFor($master)->id]);

        $response = $this->actingAs($master, 'sanctum')
            ->getJson('/api/v1/users');

        $response->assertStatus(200);

        $emails = collect($response->json())->pluck('email')->all();
        $this->assertContains('banca@lotto.com', $emails);
        $this->assertContains('grupo@lotto.com', $emails);
        $this->assertContains('taquilla@lotto.com', $emails);
        $this->assertNotContains('super@lotto.com', $emails);
    }

    public function test_banca_can_only_create_groups_in_its_own_banca()
    {
        $banca1 = Banca::factory()->create(['name' => 'Banca 1']);
        $banca2 = Banca::factory()->create(['name' => 'Banca 2']);

        $userBanca1 = User::factory()->create([
            'banca_id' => $banca1->id,
        ]);
        $userBanca1->assignRole('banca');

        // Intentar crear grupo en banca 2 (debe fallar)
        $response = $this->actingAs($userBanca1, 'sanctum')
            ->postJson('/api/v1/grupos', [
                'name' => 'Grupo Test',
                'code' => 'GT999',
                'banca_id' => $banca2->id,
                'user_name' => 'Usuario Grupo',
                'user_email' => 'grupo_test@test.com',
                'user_password' => 'password123',
            ]);

        $response->assertStatus(403);

        // Intentar crear grupo en banca 1 (debe funcionar)
        $response = $this->actingAs($userBanca1, 'sanctum')
            ->postJson('/api/v1/grupos', [
                'name' => 'Grupo Test',
                'code' => 'GT998',
                'banca_id' => $banca1->id,
                'user_name' => 'Usuario Grupo',
                'user_email' => 'grupo_test2@test.com',
                'user_password' => 'password123',
            ]);

        $response->assertStatus(201);
    }

    public function test_banca_puede_eliminar_usuario_de_rango_menor_en_su_banca()
    {
        // WU-1b (#84): la banca ya puede borrar usuarios de su subárbol o
        // creados por ella mientras sean de rango estrictamente menor.
        $banca = User::where('email', 'banca@lotto.com')->firstOrFail();
        $target = User::where('email', 'taquilla@lotto.com')->firstOrFail();

        $this->actingAs($banca, 'sanctum')
            ->deleteJson('/api/v1/users/'.$target->id, ['reason_code' => 'employee_offboarding'])
            ->assertStatus(200);

        $this->assertDatabaseMissing('users', ['id' => $target->id]);
    }

    public function test_grupo_puede_eliminar_usuario_de_rango_menor_en_su_grupo()
    {
        $grupo = User::where('email', 'grupo@lotto.com')->firstOrFail();
        $target = User::where('email', 'demo@lotto.com')->firstOrFail();

        $this->actingAs($grupo, 'sanctum')
            ->deleteJson('/api/v1/users/'.$target->id, ['reason_code' => 'employee_offboarding'])
            ->assertStatus(200);

        $this->assertDatabaseMissing('users', ['id' => $target->id]);
    }

    public function test_agencia_puede_eliminar_usuario_de_rango_menor_en_su_local()
    {
        $agencia = User::where('email', 'agencia@lotto.com')->firstOrFail();
        $local = $agencia->operador->entidad;

        $taquilla = Taquilla::factory()->create([
            'grupo_id' => $local->grupo_id,
            'agencia_id' => $local->id,
            'active' => true,
        ]);

        $target = User::factory()->withRole('taquilla')->create([
            'banca_id' => $local->grupo->banca_id,
            'grupo_id' => $local->grupo_id,
            'agencia_id' => $local->id,
            'taquilla_id' => $taquilla->id,
            'created_by' => $agencia->id,
        ]);

        $this->actingAs($agencia, 'sanctum')
            ->deleteJson('/api/v1/users/'.$target->id, ['reason_code' => 'employee_offboarding'])
            ->assertStatus(200);

        $this->assertDatabaseMissing('users', ['id' => $target->id]);
    }

    public function test_master_no_puede_eliminar_a_otro_master()
    {
        $master = User::where('email', 'master@lotto.com')->firstOrFail();
        Banca::where('code', 'BT001')->update(['master_id' => $this->masterEntityFor($master)->id]);

        $otroMaster = User::factory()->withRole('master')->create();

        $this->actingAs($master, 'sanctum')
            ->deleteJson('/api/v1/users/'.$otroMaster->id)
            ->assertStatus(403);

        $this->assertDatabaseHas('users', ['id' => $otroMaster->id]);
    }

    public function test_grupo_can_only_create_taquillas_in_its_own_grupo()
    {
        $banca = Banca::factory()->create();
        $grupo1 = Grupo::factory()->create(['name' => 'Grupo 1', 'banca_id' => $banca->id]);
        $grupo2 = Grupo::factory()->create(['name' => 'Grupo 2', 'banca_id' => $banca->id]);
        $local1 = Agencia::factory()->create(['grupo_id' => $grupo1->id, 'active' => true]);
        $local2 = Agencia::factory()->create(['grupo_id' => $grupo2->id, 'active' => true]);

        $userGrupo1 = User::factory()->create([
            'grupo_id' => $grupo1->id,
        ]);
        $userGrupo1->assignRole('grupo');

        // Intentar crear taquilla en grupo 2 (debe fallar)
        $response = $this->actingAs($userGrupo1, 'sanctum')
            ->postJson('/api/v1/taquillas', [
                'name' => 'Taquilla Test',
                'code' => 'TT999',
                'grupo_id' => $grupo2->id,
                'agencia_id' => $local2->id,
                'user_name' => 'Usuario Taquilla',
                'user_email' => 'taquilla_test@test.com',
                'user_password' => 'password123',
            ]);

        $response->assertStatus(403);

        // Intentar crear taquilla en grupo 1 (debe funcionar)
        $response = $this->actingAs($userGrupo1, 'sanctum')
            ->postJson('/api/v1/taquillas', [
                'name' => 'Taquilla Test',
                'code' => 'TT998',
                'grupo_id' => $grupo1->id,
                'agencia_id' => $local1->id,
                'user_name' => 'Usuario Taquilla',
                'user_email' => 'taquilla_test2@test.com',
                'user_password' => 'password123',
            ]);

        $response->assertStatus(201);
    }

    public function test_grupo_no_excede_limite_banca()
    {
        $master = User::where('email', 'master@lotto.com')->first();
        $master->assignRole('master');

        // La banca es administrada por el master (F2: master ya no es global)
        $banca = Banca::factory()->create(['name' => 'Banca Test', 'master_id' => $this->masterEntityFor($master)->id, 'active' => true]);
        $grupo = Grupo::factory()->create(['name' => 'Grupo Test', 'banca_id' => $banca->id, 'active' => true]);

        $juego = Juego::first();
        if (! $juego) {
            $juego = Juego::create(['name' => 'Test', 'slug' => 'test-juego', 'active' => true]);
        }

        // Configurar límite a nivel banca: max 100 BS
        JuegoLimite::create([
            'juego_id' => $juego->id,
            'entidad_tipo' => 'banca',
            'entidad_id' => $banca->id,
            'moneda' => 'bs',
            'limite_maximo' => 100,
        ]);

        // Intentar configurar límite a nivel grupo con max 200 BS (más permisivo que banca)
        $response = $this->actingAs($master, 'sanctum')
            ->putJson('/api/v1/limites/'.$juego->id, [
                'entidad_tipo' => 'grupo',
                'entidad_id' => $grupo->id,
                'moneda' => 'bs',
                'limite_maximo' => 200,
            ]);

        $response->assertStatus(422);
        $content = $response->json('message') ?? $response->getContent();
        $this->assertStringContainsString('100', $content);
    }

    // ==================================================
    // ROL AGENCIA (local físico)
    // ==================================================

    public function test_agencia_lista_solo_las_taquillas_de_su_local()
    {
        $agencia = User::where('email', 'agencia@lotto.com')->first();
        $agencia->assignRole('agencia');

        $local = $agencia->operador->entidad;
        $taquillaPropia = Taquilla::factory()->create([
            'grupo_id' => $local->grupo_id,
            'agencia_id' => $local->id,
            'active' => true,
        ]);
        // Taquilla de otro local: fuera del alcance
        $taquillaOtroLocal = Taquilla::factory()->create(['active' => true]);

        $response = $this->actingAs($agencia, 'sanctum')
            ->getJson('/api/v1/taquillas');

        $response->assertStatus(200);

        $ids = collect($response->json())->pluck('id')->all();
        $this->assertContains($taquillaPropia->id, $ids);
        $this->assertNotContains($taquillaOtroLocal->id, $ids);
    }

    public function test_agencia_no_accede_a_bancas_ni_grupos()
    {
        $agencia = User::where('email', 'agencia@lotto.com')->first();
        $agencia->assignRole('agencia');

        $this->actingAs($agencia, 'sanctum')
            ->getJson('/api/v1/bancas')
            ->assertStatus(403);

        $this->actingAs($agencia, 'sanctum')
            ->getJson('/api/v1/grupos')
            ->assertStatus(403);
    }

    public function test_agencia_configura_limites_de_su_agencia_y_sus_taquillas_pero_no_de_la_banca()
    {
        $agencia = User::where('email', 'agencia@lotto.com')->first();
        $agencia->assignRole('agencia');
        $local = $agencia->operador->entidad;

        $juego = Juego::where('slug', 'lotto-activo')->firstOrFail();
        $banca = Banca::where('code', 'BT001')->firstOrFail();

        $taquilla = Taquilla::factory()->create([
            'grupo_id' => $local->grupo_id,
            'agencia_id' => $local->id,
            'active' => true,
        ]);

        $this->actingAs($agencia, 'sanctum')
            ->putJson('/api/v1/limites/'.$juego->id, [
                'entidad_tipo' => 'agencia',
                'entidad_id' => $local->id,
                'moneda' => 'bs',
                'limite_maximo' => 100,
            ])
            ->assertSuccessful();

        $this->assertDatabaseHas('juego_limites', [
            'juego_id' => $juego->id,
            'entidad_tipo' => 'agencia',
            'entidad_id' => $local->id,
            'moneda' => 'bs',
            'limite_maximo' => 100,
        ]);

        $this->actingAs($agencia, 'sanctum')
            ->putJson('/api/v1/limites/'.$juego->id, [
                'entidad_tipo' => 'taquilla',
                'entidad_id' => $taquilla->id,
                'moneda' => 'bs',
                'limite_maximo' => 90,
            ])
            ->assertSuccessful();

        $this->assertDatabaseHas('juego_limites', [
            'juego_id' => $juego->id,
            'entidad_tipo' => 'taquilla',
            'entidad_id' => $taquilla->id,
            'moneda' => 'bs',
            'limite_maximo' => 90,
        ]);

        $this->actingAs($agencia, 'sanctum')
            ->putJson('/api/v1/limites/'.$juego->id, [
                'entidad_tipo' => 'banca',
                'entidad_id' => $banca->id,
                'moneda' => 'bs',
                'limite_maximo' => 100,
            ])
            ->assertStatus(403);
    }

    public function test_grupo_no_configura_limites_de_banca()
    {
        $grupo = User::where('email', 'grupo@lotto.com')->first();
        $grupo->assignRole('grupo');

        $juego = Juego::first();
        $banca = Banca::where('code', 'BT001')->first();

        // Nivel banca (sin grupo_id) queda fuera del subárbol del grupo
        $this->actingAs($grupo, 'sanctum')
            ->putJson('/api/v1/limites/'.$juego->id, [
                'entidad_tipo' => 'banca',
                'entidad_id' => $banca->id,
                'moneda' => 'bs',
                'limite_maximo' => 100,
            ])
            ->assertStatus(403);
    }

    public function test_grupo_configura_limites_de_sus_taquillas()
    {
        $grupoUser = User::where('email', 'grupo@lotto.com')->first();
        $grupoUser->assignRole('grupo');

        $juego = Juego::first();
        $banca = Banca::where('code', 'BT001')->first();
        $grupo = Grupo::where('code', 'GT001')->first();
        $taquilla = Taquilla::where('grupo_id', $grupo->id)->first();

        $this->actingAs($grupoUser, 'sanctum')
            ->putJson('/api/v1/limites/'.$juego->id, [
                'entidad_tipo' => 'taquilla',
                'entidad_id' => $taquilla->id,
                'moneda' => 'bs',
                'limite_maximo' => 100,
            ])
            ->assertSuccessful();

        $this->assertDatabaseHas('juego_limites', [
            'juego_id' => $juego->id,
            'entidad_tipo' => 'taquilla',
            'entidad_id' => $taquilla->id,
            'moneda' => 'bs',
        ]);
    }
}
