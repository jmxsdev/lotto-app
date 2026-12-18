<?php

namespace Tests\Feature;

use App\Models\Banca;
use App\Models\Grupo;
use App\Models\Operador;
use App\Models\Taquilla;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * PR 3 — gestion-usuarios (backend).
 *
 * El UserController acepta vínculos de entidad (banca_id/grupo_id/taquilla_id)
 * con autorización jerárquica, derivación automática de la cadena y
 * consistencia rol ↔ vínculo. El index y el update respetan el alcance.
 */
class GestionUsuariosTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    private function superUser(): User
    {
        $super = User::where('email', 'super@lotto.com')->first();
        $super->assignRole('super_master');

        return $super;
    }

    private function masterUser(): User
    {
        $master = User::where('email', 'master@lotto.com')->first();
        $master->assignRole('master');
        // F2: el master administra la banca sembrada (ya no es global)
        Banca::where('code', 'BT001')->update(['master_id' => $this->masterEntityFor($master)->id]);

        return $master;
    }

    private function bancaUser(): User
    {
        $user = User::where('email', 'banca@lotto.com')->first();
        $user->assignRole('banca');

        return $user;
    }

    private function grupoUser(): User
    {
        $user = User::where('email', 'grupo@lotto.com')->first();
        $user->assignRole('grupo');

        return $user;
    }

    private function bancaSeeded(): Banca
    {
        return Banca::where('code', 'BT001')->first();
    }

    private function grupoSeeded(): Grupo
    {
        return Grupo::where('code', 'GT001')->first();
    }

    private function taquillaSeeded(): Taquilla
    {
        return Taquilla::where('code', 'TT001')->first();
    }

    private function payloadUsuario(array $overrides = []): array
    {
        return array_merge([
            'user_name' => 'Usuario Nuevo',
            'user_email' => 'nuevo-'.uniqid().'@lotto.com',
            'user_password' => 'password123',
        ], $overrides);
    }

    public function test_master_no_puede_crear_usuario_adicional_para_una_banca_con_operador()
    {
        $banca = $this->bancaSeeded();
        $usuariosAntes = User::query()->count();
        $operadoresAntes = Operador::query()->count();

        $response = $this->actingAs($this->masterUser(), 'sanctum')
            ->postJson('/api/v1/users', $this->payloadUsuario([
                'role' => 'banca',
                'banca_id' => $banca->id,
            ]));

        $response->assertStatus(422)
            ->assertJsonStructure(['message', 'errors' => ['operador']]);

        $this->assertSame($usuariosAntes, User::query()->count());
        $this->assertSame($operadoresAntes, Operador::query()->count());
    }

    public function test_master_puede_crear_el_primer_usuario_de_una_banca_sin_operador()
    {
        $banca = Banca::create([
            'master_id' => $this->masterEntityFor($this->masterUser())->id,
            'name' => 'Banca Nueva',
            'code' => 'BN001',
            'created_by' => $this->superUser()->id,
        ]);

        $response = $this->actingAs($this->masterUser(), 'sanctum')
            ->postJson('/api/v1/users', $this->payloadUsuario([
                'role' => 'banca',
                'banca_id' => $banca->id,
            ]));

        $response->assertStatus(201)
            ->assertJsonPath('role', 'banca')
            ->assertJsonPath('banca_id', $banca->id);

        $creado = User::where('email', $response->json('email'))->firstOrFail();

        $this->assertDatabaseHas('operadores', [
            'user_id' => $creado->id,
            'entidad_tipo' => 'banca',
            'entidad_id' => $banca->id,
            'active' => true,
        ]);
        $this->assertTrue($creado->hasRole('banca'));
    }

    public function test_banca_puede_crear_usuario_para_uno_de_sus_grupos()
    {
        $grupo = Grupo::create([
            'name' => 'Grupo Nuevo',
            'code' => 'GN001',
            'banca_id' => $this->bancaSeeded()->id,
            'created_by' => $this->bancaUser()->id,
        ]);

        $response = $this->actingAs($this->bancaUser(), 'sanctum')
            ->postJson('/api/v1/users', $this->payloadUsuario([
                'role' => 'grupo',
                'grupo_id' => $grupo->id,
            ]));

        $response->assertStatus(201)
            ->assertJsonPath('role', 'grupo')
            ->assertJsonPath('grupo_id', $grupo->id)
            ->assertJsonPath('banca_id', $grupo->banca_id);

        $creado = User::where('email', $response->json('email'))->firstOrFail();

        $this->assertDatabaseHas('operadores', [
            'user_id' => $creado->id,
            'entidad_tipo' => 'grupo',
            'entidad_id' => $grupo->id,
            'active' => true,
        ]);
        $this->assertTrue($creado->hasRole('grupo'));
    }

    public function test_grupo_puede_crear_usuario_para_una_de_sus_agencias()
    {
        $taquilla = Taquilla::create([
            'name' => 'Agencia Nueva del Grupo',
            'code' => 'AGN01',
            'grupo_id' => $this->grupoSeeded()->id,
            'activation_code' => 'AGN01-CODE',
            'active' => true,
            'created_by' => $this->grupoUser()->id,
        ]);

        $response = $this->actingAs($this->grupoUser(), 'sanctum')
            ->postJson('/api/v1/users', $this->payloadUsuario([
                'role' => 'taquilla',
                'taquilla_id' => $taquilla->id,
            ]));

        $response->assertStatus(201)
            ->assertJsonPath('role', 'taquilla')
            ->assertJsonPath('taquilla_id', $taquilla->id)
            ->assertJsonPath('grupo_id', $taquilla->grupo_id)
            ->assertJsonPath('banca_id', $taquilla->grupo->banca_id);

        $creado = User::where('email', $response->json('email'))->firstOrFail();

        $this->assertDatabaseHas('operadores', [
            'user_id' => $creado->id,
            'entidad_tipo' => 'taquilla',
            'entidad_id' => $taquilla->id,
            'active' => true,
        ]);
        $this->assertTrue($creado->hasRole('taquilla'));
    }

    public function test_banca_no_puede_crear_usuario_para_otra_banca()
    {
        $otraBanca = Banca::create(['master_id' => $this->masterAjenoId(), 'name' => 'Otra Banca', 'code' => 'OB001', 'created_by' => $this->superUser()->id]);
        $otroGrupo = Grupo::create(['name' => 'Grupo Otra Banca', 'code' => 'GOB01', 'banca_id' => $otraBanca->id, 'created_by' => $this->superUser()->id]);

        // Vínculo directo a otra banca
        $response = $this->actingAs($this->bancaUser(), 'sanctum')
            ->postJson('/api/v1/users', $this->payloadUsuario([
                'role' => 'banca',
                'banca_id' => $otraBanca->id,
            ]));

        $response->assertStatus(403);

        // Vínculo a un grupo de otra banca
        $response = $this->actingAs($this->bancaUser(), 'sanctum')
            ->postJson('/api/v1/users', $this->payloadUsuario([
                'role' => 'grupo',
                'grupo_id' => $otroGrupo->id,
            ]));

        $response->assertStatus(403);
    }

    public function test_grupo_no_puede_crear_usuario_para_agencia_de_otro_grupo()
    {
        $banca = $this->bancaSeeded();
        $otroGrupo = Grupo::create(['name' => 'Otro Grupo', 'code' => 'OG001', 'banca_id' => $banca->id, 'created_by' => $this->superUser()->id]);
        $otraTaquilla = Taquilla::create([
            'name' => 'Otra Agencia',
            'code' => 'OT001',
            'grupo_id' => $otroGrupo->id,
            'activation_code' => 'OTRA-CODE',
            'active' => true,
            'created_by' => $this->superUser()->id,
        ]);

        $response = $this->actingAs($this->grupoUser(), 'sanctum')
            ->postJson('/api/v1/users', $this->payloadUsuario([
                'role' => 'taquilla',
                'taquilla_id' => $otraTaquilla->id,
            ]));

        $response->assertStatus(403);
    }

    public function test_usuario_sin_vinculo_de_entidad_recibe_422()
    {
        // Rol banca sin banca_id
        $response = $this->actingAs($this->masterUser(), 'sanctum')
            ->postJson('/api/v1/users', $this->payloadUsuario(['role' => 'banca']));

        $response->assertStatus(422)
            ->assertJsonValidationErrors('banca_id');

        // Rol grupo sin grupo_id
        $response = $this->actingAs($this->masterUser(), 'sanctum')
            ->postJson('/api/v1/users', $this->payloadUsuario(['role' => 'grupo']));

        $response->assertStatus(422)
            ->assertJsonValidationErrors('grupo_id');

        // Rol taquilla sin taquilla_id
        $response = $this->actingAs($this->masterUser(), 'sanctum')
            ->postJson('/api/v1/users', $this->payloadUsuario(['role' => 'taquilla']));

        $response->assertStatus(422)
            ->assertJsonValidationErrors('taquilla_id');
    }

    public function test_taquilla_id_deriva_banca_y_grupo_automaticamente()
    {
        $taquilla = Taquilla::create([
            'name' => 'Taquilla Derivada',
            'code' => 'TD001',
            'grupo_id' => $this->grupoSeeded()->id,
            'activation_code' => 'TD001-CODE',
            'active' => true,
            'created_by' => $this->superUser()->id,
        ]);

        $response = $this->actingAs($this->superUser(), 'sanctum')
            ->postJson('/api/v1/users', $this->payloadUsuario([
                'role' => 'taquilla',
                'taquilla_id' => $taquilla->id,
            ]));

        $response->assertStatus(201)
            ->assertJsonPath('taquilla_id', $taquilla->id)
            ->assertJsonPath('grupo_id', $taquilla->grupo_id)
            ->assertJsonPath('banca_id', $taquilla->grupo->banca_id);
    }

    public function test_una_entidad_no_admite_un_segundo_usuario()
    {
        $taquilla = $this->taquillaSeeded();

        $response = $this->actingAs($this->superUser(), 'sanctum')
            ->postJson('/api/v1/users', $this->payloadUsuario([
                'role' => 'taquilla',
                'taquilla_id' => $taquilla->id,
            ]));

        $response->assertStatus(422)
            ->assertJsonStructure(['message', 'errors' => ['operador']]);

        // La taquilla sembrada conserva un único operador activo.
        $this->assertSame(1, Operador::query()
            ->where('entidad_tipo', 'taquilla')
            ->where('entidad_id', $taquilla->id)
            ->where('active', true)
            ->count());
    }

    public function test_index_banca_solo_ve_usuarios_de_su_banca()
    {
        $otraBanca = Banca::create(['master_id' => $this->masterAjenoId(), 'name' => 'Banca Ajena', 'code' => 'BA001', 'created_by' => $this->superUser()->id]);
        $usuarioAjeno = User::factory()->create([
            'banca_id' => $otraBanca->id,
        ]);
        $usuarioAjeno->assignRole('banca');

        $response = $this->actingAs($this->bancaUser(), 'sanctum')
            ->getJson('/api/v1/users');

        $response->assertStatus(200);

        $emails = collect($response->json())->pluck('email');

        // Usuarios de su banca (vía cadena)
        $this->assertContains('banca@lotto.com', $emails);
        $this->assertContains('grupo@lotto.com', $emails);
        $this->assertContains('taquilla@lotto.com', $emails);
        $this->assertContains('demo@lotto.com', $emails);

        // Fuera de su alcance
        $this->assertNotContains('super@lotto.com', $emails);
        $this->assertNotContains('master@lotto.com', $emails);
        $this->assertNotContains($usuarioAjeno->email, $emails);
    }

    public function test_index_grupo_solo_ve_usuarios_de_su_grupo()
    {
        $response = $this->actingAs($this->grupoUser(), 'sanctum')
            ->getJson('/api/v1/users');

        $response->assertStatus(200);

        $emails = collect($response->json())->pluck('email');

        // Usuarios de su grupo y sus agencias
        $this->assertContains('grupo@lotto.com', $emails);
        $this->assertContains('taquilla@lotto.com', $emails);
        $this->assertContains('demo@lotto.com', $emails);

        // Fuera de su alcance
        $this->assertNotContains('banca@lotto.com', $emails);
        $this->assertNotContains('super@lotto.com', $emails);
        $this->assertNotContains('master@lotto.com', $emails);
    }

    public function test_banca_puede_eliminar_usuarios_de_rango_menor_de_su_banca()
    {
        // WU-1b (#84): el borrado dejó de exigir super_master|master. La banca
        // puede borrar usuarios de su subárbol/creados de rango menor.
        $taquillaUser = User::where('email', 'taquilla@lotto.com')->first();

        $response = $this->actingAs($this->bancaUser(), 'sanctum')
            ->deleteJson('/api/v1/users/'.$taquillaUser->id, ['reason_code' => 'employee_offboarding']);

        $response->assertStatus(200);

        $this->assertDatabaseMissing('users', ['id' => $taquillaUser->id]);
    }

    public function test_banca_no_puede_eliminar_a_un_par_de_otra_banca()
    {
        $otraBanca = Banca::create(['master_id' => $this->masterAjenoId(), 'name' => 'Banca Par', 'code' => 'BP001', 'created_by' => $this->superUser()->id]);
        $par = User::factory()->create(['banca_id' => $otraBanca->id]);
        $par->assignRole('banca');

        $response = $this->actingAs($this->bancaUser(), 'sanctum')
            ->deleteJson('/api/v1/users/'.$par->id);

        $response->assertStatus(403);
        $this->assertDatabaseHas('users', ['id' => $par->id]);
    }

    public function test_master_puede_eliminar_usuarios_de_su_alcance()
    {
        $master = $this->masterUser(); // ya administra BT001 (banca sembrada)

        $taquillaUser = User::where('email', 'taquilla@lotto.com')->first();

        $response = $this->actingAs($master, 'sanctum')
            ->deleteJson('/api/v1/users/'.$taquillaUser->id, ['reason_code' => 'employee_offboarding']);

        $response->assertStatus(200);

        $this->assertDatabaseMissing('users', ['id' => $taquillaUser->id]);
    }

    public function test_grupo_puede_actualizar_usuarios_de_su_grupo()
    {
        $taquillaUser = User::where('email', 'taquilla@lotto.com')->first();

        $response = $this->actingAs($this->grupoUser(), 'sanctum')
            ->putJson('/api/v1/users/'.$taquillaUser->id, [
                'name' => 'Agencia Renombrada',
            ]);

        $response->assertStatus(200)
            ->assertJsonPath('name', 'Agencia Renombrada');
    }

    public function test_banca_no_puede_actualizar_usuarios_de_otra_banca()
    {
        $otraBanca = Banca::create(['master_id' => $this->masterAjenoId(), 'name' => 'Banca Ajena U', 'code' => 'BAU01', 'created_by' => $this->superUser()->id]);
        $usuarioAjeno = User::factory()->create([
            'banca_id' => $otraBanca->id,
        ]);
        $usuarioAjeno->assignRole('taquilla');

        $response = $this->actingAs($this->bancaUser(), 'sanctum')
            ->putJson('/api/v1/users/'.$usuarioAjeno->id, [
                'name' => 'Intento de Cambio',
            ]);

        $response->assertStatus(403);
    }

    public function test_grupo_puede_revincular_usuario_a_otra_agencia_de_su_grupo()
    {
        $grupo = $this->grupoSeeded();
        $nuevaTaquilla = Taquilla::create([
            'name' => 'Agencia Nueva',
            'code' => 'AN001',
            'grupo_id' => $grupo->id,
            'activation_code' => 'AN001-CODE',
            'active' => true,
            'created_by' => $this->superUser()->id,
        ]);

        $taquillaUser = User::where('email', 'taquilla@lotto.com')->first();

        $response = $this->actingAs($this->grupoUser(), 'sanctum')
            ->putJson('/api/v1/users/'.$taquillaUser->id, [
                'taquilla_id' => $nuevaTaquilla->id,
            ]);

        $response->assertStatus(200)
            ->assertJsonPath('taquilla_id', $nuevaTaquilla->id);

        $this->assertDatabaseHas('operadores', [
            'user_id' => $taquillaUser->id,
            'entidad_tipo' => 'taquilla',
            'entidad_id' => $nuevaTaquilla->id,
            'active' => true,
        ]);
    }

    public function test_banca_no_puede_asignar_rol_master()
    {
        $response = $this->actingAs($this->bancaUser(), 'sanctum')
            ->postJson('/api/v1/users', $this->payloadUsuario([
                'role' => 'master',
            ]));

        $response->assertStatus(403);
    }

    public function test_super_master_de_otro_arbol_no_puede_gestionar_al_usuario_del_super_master_ajeno(): void
    {
        $super = $this->superUser();
        $usuarioAjeno = User::factory()->withRole('super_master')->create([
            'name' => 'Super Ajeno',
            'email' => 'super-ajeno@lotto.com',
        ]);
        $entidadAjena = $this->superEntityFor($usuarioAjeno);

        // Edición de la ficha del usuario ajeno.
        $this->actingAs($super, 'sanctum')
            ->putJson('/api/v1/users/'.$usuarioAjeno->id, ['name' => 'Intento de cambio'])
            ->assertStatus(403);

        // Reasignación de rol sobre el usuario ajeno.
        $this->actingAs($super, 'sanctum')
            ->putJson('/api/v1/users/'.$usuarioAjeno->id, ['role' => 'master'])
            ->assertStatus(403);

        // Borrado del usuario ajeno.
        $this->actingAs($super, 'sanctum')
            ->deleteJson('/api/v1/users/'.$usuarioAjeno->id, ['reason_code' => 'employee_offboarding'])
            ->assertStatus(403);

        $this->assertDatabaseHas('users', [
            'id' => $usuarioAjeno->id,
            'name' => 'Super Ajeno',
            'email' => 'super-ajeno@lotto.com',
        ]);
        $this->assertDatabaseHas('operadores', [
            'user_id' => $usuarioAjeno->id,
            'entidad_tipo' => 'super_master',
            'entidad_id' => $entidadAjena->id,
            'active' => true,
        ]);
        $this->assertTrue($usuarioAjeno->fresh()->hasRole('super_master'));
        $this->assertDatabaseMissing('audit_events', [
            'action' => 'user.updated',
            'entity_id' => $usuarioAjeno->id,
        ]);
        $this->assertDatabaseMissing('audit_events', [
            'action' => 'user.deleted',
            'entity_id' => $usuarioAjeno->id,
        ]);
    }

    public function test_super_master_de_otro_arbol_no_puede_crear_un_usuario_con_rol_super_master(): void
    {
        $super = $this->superUser();
        $payload = $this->payloadUsuario(['role' => 'super_master']);

        $this->actingAs($super, 'sanctum')
            ->postJson('/api/v1/users', $payload)
            ->assertStatus(403);

        $this->assertDatabaseMissing('users', ['email' => $payload['user_email']]);
        $this->assertDatabaseMissing('audit_events', ['action' => 'user.created']);
    }
}
