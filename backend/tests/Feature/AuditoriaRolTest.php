<?php

namespace Tests\Feature;

use App\Models\Banca;
use App\Models\Master;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * El rol de un usuario no cambia una vez asignado.
 *
 * `UserController::update` rechaza con 422 cualquier rol distinto al set
 * actual, sin mutar el usuario ni registrar eventos. Reenviar el mismo rol es
 * idempotente y no emite eventos de rol. El legacy `logs` sigue sin existir.
 */
class AuditoriaRolTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    private function superUser(): User
    {
        $super = User::factory()->withRole('super_master')->create();
        $this->superEntityFor($super);

        return $super;
    }

    private function bancaDelSuper(User $super): Banca
    {
        $master = Master::factory()->create([
            'super_master_id' => $super->operador->entidad->id,
        ]);

        return Banca::factory()->create(['master_id' => $master->id]);
    }

    public function test_cambio_de_rol_es_rechazado_sin_eventos_ni_mutacion(): void
    {
        $actor = $this->superUser();
        $banca = $this->bancaDelSuper($actor);
        $target = User::factory()->withRole('taquilla')->create([
            'banca_id' => $banca->id,
        ]);

        $response = $this->actingAs($actor, 'sanctum')
            ->putJson('/api/v1/users/'.$target->id, [
                'role' => 'master',
                'reason_code' => 'data_correction',
            ]);

        $response->assertStatus(422)
            ->assertJsonPath('message', 'El rol de un usuario no puede cambiarse una vez asignado.')
            ->assertJsonPath('errors.role.0', 'El rol de un usuario no puede cambiarse una vez asignado.');

        $this->assertSame(['taquilla'], $target->fresh()->getRoleNames()->all());

        $this->assertDatabaseMissing('audit_events', ['action' => 'user.role_changed']);
        $this->assertDatabaseMissing('audit_events', ['action' => 'user.permissions_changed']);
        $this->assertDatabaseMissing('audit_events', [
            'entity_type' => 'user',
            'entity_id' => $target->id,
        ]);

        // The audit event replaces the legacy operational log.
        $this->assertDatabaseMissing('logs', ['action' => 'user.role_changed']);
    }

    public function test_mismo_rol_no_registra_role_changed(): void
    {
        $actor = $this->superUser();
        $target = User::factory()->withRole('master')->create();
        $this->masterEntityFor($target);

        $response = $this->actingAs($actor, 'sanctum')
            ->putJson('/api/v1/users/'.$target->id, ['role' => 'master']);

        $response->assertStatus(200);

        // Un cambio que no toca el rol tampoco emite el evento de rol.
        $response = $this->actingAs($actor, 'sanctum')
            ->putJson('/api/v1/users/'.$target->id, ['name' => 'Solo Renombrado']);

        $response->assertStatus(200)
            ->assertJsonPath('name', 'Solo Renombrado');

        $this->assertDatabaseMissing('audit_events', ['action' => 'user.role_changed']);
        $this->assertDatabaseMissing('audit_events', ['action' => 'user.permissions_changed']);
    }

    public function test_cambio_de_rol_no_deja_evento_con_scope_ni_razon(): void
    {
        $actor = $this->superUser();
        $banca = $this->bancaDelSuper($actor);
        $target = User::factory()->withRole('banca')->create([
            'banca_id' => $banca->id,
            'email' => 'target-auditado@test.com',
        ]);

        $this->actingAs($actor, 'sanctum')
            ->putJson('/api/v1/users/'.$target->id, [
                'role' => 'master',
                'reason_code' => 'business_decision',
                'reason_text' => 'Role updated by operations',
            ])
            ->assertStatus(422)
            ->assertJsonPath('errors.role.0', 'El rol de un usuario no puede cambiarse una vez asignado.');

        // Ni el rol cambia ni queda rastro de auditoría del intento.
        $this->assertSame(['banca'], $target->fresh()->getRoleNames()->all());
        $this->assertDatabaseMissing('audit_events', [
            'entity_type' => 'user',
            'entity_id' => $target->id,
        ]);
    }

    public function test_403_no_registra_evento_de_rol(): void
    {
        $bancaPropia = Banca::factory()->create();
        $bancaAjena = Banca::factory()->create();

        $actor = User::factory()->withRole('banca')->create(['banca_id' => $bancaPropia->id]);
        $target = User::factory()->withRole('taquilla')->create(['banca_id' => $bancaAjena->id]);

        $response = $this->actingAs($actor, 'sanctum')
            ->putJson('/api/v1/users/'.$target->id, [
                'role' => 'master',
                'reason_code' => 'data_correction',
            ]);

        $response->assertStatus(403);

        $this->assertDatabaseMissing('audit_events', ['action' => 'user.role_changed']);
        $this->assertDatabaseMissing('audit_events', ['action' => 'user.permissions_changed']);
        $this->assertSame(['taquilla'], $target->fresh()->getRoleNames()->all());
    }
}
