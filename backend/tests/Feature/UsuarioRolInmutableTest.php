<?php

namespace Tests\Feature;

use App\Models\AuditEvent;
use App\Models\Banca;
use App\Models\Master;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Lotto\Kernel\Identidad\Domain\Excepcion\RolInmutable;
use Tests\TestCase;

/**
 * El rol de un usuario no cambia una vez asignado.
 *
 * Reenviar el mismo rol es idempotente; pedir un rol distinto es un error de
 * dominio (422) que no muta nada ni deja rastro de auditoría. Las altas
 * (asignación inicial) conservan su comportamiento.
 */
class UsuarioRolInmutableTest extends TestCase
{
    use RefreshDatabase;

    private const MENSAJE_ROL_INMUTABLE = 'El rol de un usuario no puede cambiarse una vez asignado.';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    private function actorSuper(): User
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

    /**
     * Usuario con rol `banca` dentro del árbol del actor.
     */
    private function usuarioBanca(User $actor, Banca $banca, string $name = 'Nombre Original'): User
    {
        return User::factory()->withRole('banca')->create([
            'banca_id' => $banca->id,
            'name' => $name,
        ]);
    }

    /**
     * @return array<int, string>
     */
    private function rolesDe(User $user): array
    {
        return $user->fresh()->getRoleNames()->sort()->values()->all();
    }

    private function eventosDelUsuario(User $user): int
    {
        return AuditEvent::query()
            ->where('entity_type', 'user')
            ->where('entity_id', $user->id)
            ->count();
    }

    public function test_reenviar_el_mismo_rol_es_idempotente_y_aplica_el_resto_del_payload(): void
    {
        $actor = $this->actorSuper();
        $banca = $this->bancaDelSuper($actor);
        $target = $this->usuarioBanca($actor, $banca);

        $response = $this->actingAs($actor, 'sanctum')
            ->putJson('/api/v1/users/'.$target->id, [
                'role' => 'banca',
                'name' => 'Nombre Nuevo',
            ]);

        $response->assertStatus(200)
            ->assertJsonPath('role', 'banca')
            ->assertJsonPath('name', 'Nombre Nuevo');

        $this->assertSame(['banca'], $this->rolesDe($target));
        $this->assertSame('Nombre Nuevo', $target->fresh()->name);

        $this->assertDatabaseMissing('audit_events', ['action' => 'user.role_changed']);
        $this->assertDatabaseMissing('audit_events', ['action' => 'user.permissions_changed']);
        $this->assertDatabaseHas('audit_events', [
            'action' => 'user.updated',
            'entity_type' => 'user',
            'entity_id' => $target->id,
        ]);
    }

    public function test_pedir_un_rol_distinto_devuelve_422_sin_mutar_ni_auditar(): void
    {
        $actor = $this->actorSuper();
        $banca = $this->bancaDelSuper($actor);
        $target = $this->usuarioBanca($actor, $banca);

        $response = $this->actingAs($actor, 'sanctum')
            ->putJson('/api/v1/users/'.$target->id, [
                'role' => 'master',
                'name' => 'Intento De Cambio',
                'reason_code' => 'data_correction',
            ]);

        $response->assertStatus(422)
            ->assertJsonPath('message', self::MENSAJE_ROL_INMUTABLE)
            ->assertJsonPath('errors.role.0', self::MENSAJE_ROL_INMUTABLE);

        $this->assertSame(['banca'], $this->rolesDe($target));
        $this->assertSame('Nombre Original', $target->fresh()->name);
        $this->assertSame(0, $this->eventosDelUsuario($target));
    }

    public function test_actor_sin_permiso_sobre_el_target_recibe_403_aunque_el_rol_sea_distinto(): void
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
        $this->assertNull($response->json('errors'));

        $this->assertSame(['taquilla'], $this->rolesDe($target));
        $this->assertSame(0, $this->eventosDelUsuario($target));
    }

    public function test_sin_rol_en_el_payload_el_update_no_toca_el_rol(): void
    {
        $actor = $this->actorSuper();
        $banca = $this->bancaDelSuper($actor);
        $target = $this->usuarioBanca($actor, $banca);

        $response = $this->actingAs($actor, 'sanctum')
            ->putJson('/api/v1/users/'.$target->id, ['name' => 'Solo Renombrado']);

        $response->assertStatus(200)
            ->assertJsonPath('name', 'Solo Renombrado');

        $this->assertSame(['banca'], $this->rolesDe($target));
        $this->assertDatabaseMissing('audit_events', ['action' => 'user.role_changed']);
        $this->assertDatabaseMissing('audit_events', ['action' => 'user.permissions_changed']);
    }

    public function test_el_put_nunca_asigna_el_rol_inicial_a_un_usuario_sin_rol(): void
    {
        $actor = $this->actorSuper();
        $target = User::factory()->create();

        $response = $this->actingAs($actor, 'sanctum')
            ->putJson('/api/v1/users/'.$target->id, ['role' => 'taquilla']);

        // El rol inicial solo se fija en el alta: editar un usuario sin rol se
        // rechaza por autorización, antes de llegar a la invariante.
        $response->assertStatus(403)
            ->assertJsonPath('message', 'This action is unauthorized.');
        $this->assertNull($response->json('errors'));

        $this->assertSame([], $this->rolesDe($target));
        $this->assertSame(0, $this->eventosDelUsuario($target));
    }

    public function test_edicion_de_usuario_sin_rol_y_sin_rol_en_el_payload_conserva_el_403(): void
    {
        $actor = $this->actorSuper();
        $target = User::factory()->create();

        $response = $this->actingAs($actor, 'sanctum')
            ->putJson('/api/v1/users/'.$target->id, ['name' => 'Sin Rol Actualizado']);

        $response->assertStatus(403)
            ->assertJsonPath('message', 'This action is unauthorized.');
        $this->assertNull($response->json('errors'));

        $this->assertNotSame('Sin Rol Actualizado', $target->fresh()->name);
        $this->assertSame([], $this->rolesDe($target));
        $this->assertSame(0, $this->eventosDelUsuario($target));
    }

    public function test_usuario_multi_rol_no_colapsa_a_un_solo_rol(): void
    {
        $actor = $this->actorSuper();
        $banca = $this->bancaDelSuper($actor);
        $target = User::factory()->create(['banca_id' => $banca->id]);
        $target->syncRoles(['banca', 'agencia']);

        $response = $this->actingAs($actor, 'sanctum')
            ->putJson('/api/v1/users/'.$target->id, [
                'role' => 'banca',
                'reason_code' => 'data_correction',
            ]);

        $response->assertStatus(422)
            ->assertJsonPath('message', self::MENSAJE_ROL_INMUTABLE)
            ->assertJsonPath('errors.role.0', self::MENSAJE_ROL_INMUTABLE);

        $this->assertSame(['agencia', 'banca'], $this->rolesDe($target));
        $this->assertSame(0, $this->eventosDelUsuario($target));
    }

    public function test_rol_fuera_del_catalogo_devuelve_422_de_validacion(): void
    {
        $actor = $this->actorSuper();
        $banca = $this->bancaDelSuper($actor);
        $target = $this->usuarioBanca($actor, $banca);

        $response = $this->actingAs($actor, 'sanctum')
            ->putJson('/api/v1/users/'.$target->id, [
                'role' => 'auditor',
                'name' => 'Intento De Cambio',
            ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors('role');

        $this->assertNotSame(self::MENSAJE_ROL_INMUTABLE, $response->json('errors.role.0'));
        $this->assertSame(['banca'], $this->rolesDe($target));
        $this->assertSame('Nombre Original', $target->fresh()->name);
        $this->assertSame(0, $this->eventosDelUsuario($target));
    }

    public function test_el_alta_de_usuario_sigue_asignando_el_rol_inicial(): void
    {
        $actor = $this->actorSuper();
        $banca = $this->bancaDelSuper($actor);

        $response = $this->actingAs($actor, 'sanctum')
            ->postJson('/api/v1/users', [
                'user_name' => 'Banca Nueva',
                'user_email' => 'banca-nueva-rol-inmutable@test.com',
                'user_password' => 'password123',
                'role' => 'banca',
                'banca_id' => $banca->id,
            ]);

        $response->assertStatus(201)
            ->assertJsonPath('role', 'banca');

        $creado = User::where('email', 'banca-nueva-rol-inmutable@test.com')->firstOrFail();

        $this->assertSame(['banca'], $creado->getRoleNames()->all());
    }

    public function test_el_alta_de_banca_con_usuario_sigue_asignando_el_rol_inicial(): void
    {
        $actor = $this->actorSuper();
        $master = Master::factory()->create([
            'super_master_id' => $actor->operador->entidad->id,
        ]);

        $response = $this->actingAs($actor, 'sanctum')
            ->postJson('/api/v1/bancas', [
                'name' => 'Banca Con Operador',
                'code' => 'BCO01',
                'master_id' => $master->id,
                'user_name' => 'Operador Banca',
                'user_email' => 'operador-banca-rol-inmutable@test.com',
                'user_password' => 'password123',
            ]);

        $response->assertStatus(201);

        $operador = User::where('email', 'operador-banca-rol-inmutable@test.com')->firstOrFail();

        $this->assertSame(['banca'], $operador->getRoleNames()->all());
    }

    public function test_el_rechazo_de_rol_inmutable_no_se_reporta_como_error(): void
    {
        $handler = $this->app->make(ExceptionHandler::class);

        $this->assertFalse(
            $handler->shouldReport(new RolInmutable(['banca'], 'master')),
            'Un rechazo de rol es un resultado de negocio esperado: no debe registrarse como error.',
        );
    }
}
