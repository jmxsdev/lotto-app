<?php

namespace Tests\Feature;

use App\Models\Banca;
use App\Models\Grupo;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Escrituras de rol vía Spatie en la API de usuarios.
 *
 * El rol solo se persiste en `model_has_roles` (syncRoles); la columna
 * `users.role` fue eliminada por migración. `index` filtra con el scope Spatie
 * `role()`; el login sigue exponiendo `role`/`user.role` desde el accessor
 * calculado.
 */
class UsuarioRolApiTest extends TestCase
{
    use RefreshDatabase;

    private User $super;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);

        $this->super = User::factory()->withRole('super_master')->create();
        $this->superEntityFor($this->super);
    }

    private function superUser(): User
    {
        return $this->super;
    }

    public function test_store_asigna_rol_spatie(): void
    {
        $banca = Banca::factory()->create();

        $response = $this->actingAs($this->superUser(), 'sanctum')
            ->postJson('/api/v1/users', [
                'user_name' => 'Banca Nueva',
                'user_email' => 'banca-nueva-rol@test.com',
                'user_password' => 'password123',
                'role' => 'banca',
                'banca_id' => $banca->id,
            ]);

        $response->assertStatus(201)
            ->assertJsonPath('role', 'banca');

        $created = User::where('email', 'banca-nueva-rol@test.com')->firstOrFail();

        $this->assertTrue($created->hasRole('banca'));
        $this->assertSame(['banca'], $created->getRoleNames()->all());

        $roleId = Role::where('name', 'banca')->where('guard_name', 'api')->value('id');
        $this->assertDatabaseHas('model_has_roles', [
            'role_id' => $roleId,
            'model_id' => $created->id,
            'model_type' => User::class,
        ]);
    }

    public function test_store_con_vinculo_asigna_rol_spatie(): void
    {
        $banca = Banca::factory()->create();

        $response = $this->actingAs($this->superUser(), 'sanctum')
            ->postJson('/api/v1/users', [
                'user_name' => 'Banca Nueva',
                'user_email' => 'banca-nueva@test.com',
                'user_password' => 'password123',
                'role' => 'banca',
                'banca_id' => $banca->id,
            ]);

        $response->assertStatus(201)
            ->assertJsonPath('role', 'banca')
            ->assertJsonPath('banca_id', $banca->id);

        $created = User::where('email', 'banca-nueva@test.com')->firstOrFail();
        $this->assertTrue($created->hasRole('banca'));
    }

    public function test_update_con_rol_distinto_no_cambia_el_rol_spatie(): void
    {
        $banca = Banca::factory()->create();
        $grupo = Grupo::factory()->create(['banca_id' => $banca->id]);
        $target = User::factory()->withRole('banca')->create(['banca_id' => $banca->id]);

        $response = $this->actingAs($this->superUser(), 'sanctum')
            ->putJson('/api/v1/users/'.$target->id, [
                'role' => 'grupo',
                'grupo_id' => $grupo->id,
                'reason_code' => 'data_correction',
            ]);

        $response->assertStatus(422)
            ->assertJsonPath('errors.role.0', 'El rol de un usuario no puede cambiarse una vez asignado.');

        $target->refresh();

        $this->assertTrue($target->hasRole('banca'));
        $this->assertFalse($target->hasRole('grupo'));
        $this->assertSame(['banca'], $target->getRoleNames()->all());
        $this->assertNull($target->grupo_id);
    }

    public function test_index_filtra_por_rol_spatie(): void
    {
        $super = $this->superUser();

        $master = User::factory()->withRole('master')->create(['email' => 'master-spatie@test.com']);
        $this->masterEntityFor($master);
        $taquilla = User::factory()->withRole('taquilla')->create(['email' => 'taquilla-spatie@test.com']);

        $response = $this->actingAs($super, 'sanctum')
            ->getJson('/api/v1/users?role=master');

        $response->assertStatus(200);

        $emails = collect($response->json())->pluck('email');

        $this->assertTrue($emails->contains($master->email));
        $this->assertFalse($emails->contains($taquilla->email));
    }

    public function test_login_panel_devuelve_role_de_spatie(): void
    {
        $user = User::factory()->withRole('master')->create([
            'email' => 'master-login@test.com',
            'password' => bcrypt('password'),
        ]);
        $this->masterEntityFor($user);

        $response = $this->withHeaders(['X-Panel' => 'true'])
            ->postJson('/api/v1/login', [
                'email' => 'master-login@test.com',
                'password' => 'password',
            ]);

        $response->assertStatus(200)
            ->assertJsonPath('role', 'master')
            ->assertJsonPath('user.role', 'master');
    }

    public function test_update_sin_rol_final_devuelve_403(): void
    {
        $target = User::factory()->create(); // sin rol Spatie (fail-closed)

        $response = $this->actingAs($this->superUser(), 'sanctum')
            ->putJson('/api/v1/users/'.$target->id, ['name' => 'Sin Rol Actualizado']);

        // La denegación de la política se responde con el mensaje del framework.
        $response->assertStatus(403)
            ->assertJsonPath('message', 'This action is unauthorized.');
        $this->assertNotSame('Sin Rol Actualizado', $target->fresh()->name);
    }
}
