<?php

namespace Tests\Feature;

use App\Audit\AuditAction;
use App\Audit\AuditPriority;
use App\Models\AuditEvent;
use App\Models\Banca;
use App\Models\Master;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * WU-3a-2 — `user.role_changed` audit event.
 *
 * `UserController::update` emits one P0 event per real role change inside the
 * same transaction that persists the user and `syncRoles`. A missing reason is
 * rejected with 422 and the role is rolled back. The legacy `logs` row is gone.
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

    private function auditEvent(string $action): AuditEvent
    {
        return AuditEvent::query()->where('action', $action)->latest('id')->firstOrFail();
    }

    public function test_cambio_de_rol_registra_user_role_changed(): void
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

        $response->assertStatus(200)
            ->assertJsonPath('role', 'master');

        $event = $this->auditEvent('user.role_changed');

        $this->assertSame('user', $event->actor_type);
        $this->assertSame($actor->id, $event->actor_id);
        $this->assertSame(['super_master'], $event->actor_roles);
        $this->assertSame('user', $event->entity_type);
        $this->assertSame($target->id, $event->entity_id);
        $this->assertSame(['taquilla'], $event->before['roles']);
        $this->assertSame(['master'], $event->after['roles']);
        $this->assertSame('data_correction', $event->reason_code);

        $this->assertSame(['master'], $target->fresh()->getRoleNames()->all());

        // The effective permission diff is emitted as its own P0 event.
        $permissionsEvent = $this->auditEvent('user.permissions_changed');

        $this->assertSame(AuditPriority::P0, AuditAction::UserPermissionsChanged->priority());
        $this->assertSame('user', $permissionsEvent->actor_type);
        $this->assertSame($actor->id, $permissionsEvent->actor_id);
        $this->assertSame('user', $permissionsEvent->entity_type);
        $this->assertSame($target->id, $permissionsEvent->entity_id);
        $this->assertSame('data_correction', $permissionsEvent->reason_code);

        $expectedBefore = Role::findByName('taquilla', 'api')
            ->permissions->pluck('name')->sort()->values()->all();
        $expectedAfter = Role::findByName('master', 'api')
            ->permissions->pluck('name')->sort()->values()->all();

        $this->assertSame($expectedBefore, $permissionsEvent->before['permissions']);
        $this->assertSame($expectedAfter, $permissionsEvent->after['permissions']);
        $this->assertNotSame(
            $permissionsEvent->before['permissions'],
            $permissionsEvent->after['permissions'],
        );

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

    public function test_role_event_incluye_actor_target_before_after_y_scope(): void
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
            ->assertStatus(200);

        $event = $this->auditEvent('user.role_changed');

        $this->assertSame($actor->id, $event->actor_id);
        $this->assertSame($target->id, $event->entity_id);
        $this->assertSame($banca->id, $event->banca_id);
        $this->assertSame(['banca'], $event->before['roles']);
        $this->assertSame(['master'], $event->after['roles']);
        $this->assertSame('business_decision', $event->reason_code);
        $this->assertSame('Role updated by operations', $event->reason_text);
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
