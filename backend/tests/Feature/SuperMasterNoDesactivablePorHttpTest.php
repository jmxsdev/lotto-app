<?php

namespace Tests\Feature;

use App\Models\AuditEvent;
use App\Models\Master;
use App\Models\Operador;
use App\Models\SuperMaster;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Desactivar a un super_master por HTTP (vía `PUT /api/v1/users/{id}`) está
 * denegado para todos, incluido el propio super_master.
 *
 * Lo que fija este pin: el rechazo responde 403 con el cuerpo de la policy
 * (`{"message":"No autorizado."}`), no muta al usuario y no deja eventos de
 * auditoría de desactivación ni de actualización. La recuperación de un
 * super_master inactivo es por provisioning CLI, fuera de HTTP.
 *
 * El guard solo dispara ante intención desactivante: editar otros campos de un
 * super_master activo y desactivar usuarios que no son super_master siguen
 * como hoy.
 */
final class SuperMasterNoDesactivablePorHttpTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    public function test_auto_desactivacion_de_super_master_es_rechazada_sin_mutacion_ni_auditoria(): void
    {
        $super = $this->superMasterActivo('super-auto@lotto.com');

        $response = $this->actingAs($super, 'sanctum')
            ->putJson('/api/v1/users/'.$super->id, ['active' => false]);

        $response->assertStatus(403)
            ->assertExactJson(['message' => 'No autorizado.']);

        $this->assertTrue($super->fresh()->active);
        $this->assertSame(0, $this->eventosDelUsuario($super), 'El rechazo no debe dejar eventos de auditoría del usuario.');
    }

    public function test_auto_desactivacion_de_super_master_con_motivo_valido_tambien_es_rechazada(): void
    {
        $super = $this->superMasterActivo('super-auto-motivo@lotto.com');

        $response = $this->actingAs($super, 'sanctum')
            ->putJson('/api/v1/users/'.$super->id, [
                'active' => false,
                'reason_code' => 'employee_offboarding',
            ]);

        $response->assertStatus(403)
            ->assertExactJson(['message' => 'No autorizado.']);

        $this->assertTrue($super->fresh()->active);
        $this->assertSame(0, $this->eventosDelUsuario($super));
    }

    public function test_desactivacion_de_super_master_por_tercero_es_rechazada_sin_mutacion_ni_auditoria(): void
    {
        $super = $this->superMasterActivo('super-objetivo@lotto.com');
        $tercero = $this->masterDeOtroArbol('master-tercero@lotto.com');

        $response = $this->actingAs($tercero, 'sanctum')
            ->putJson('/api/v1/users/'.$super->id, [
                'active' => false,
                'reason_code' => 'employee_offboarding',
            ]);

        $response->assertStatus(403)
            ->assertExactJson(['message' => 'No autorizado.']);

        $this->assertTrue($super->fresh()->active);
        $this->assertSame(0, $this->eventosDelUsuario($super));
    }

    public function test_desactivacion_de_super_master_por_super_de_otro_arbol_es_rechazada_sin_mutacion_ni_auditoria(): void
    {
        $super = $this->superMasterActivo('super-objetivo-ajeno@lotto.com');
        $otroSuper = $this->superMasterActivo('super-actor-ajeno@lotto.com');

        $response = $this->actingAs($otroSuper, 'sanctum')
            ->putJson('/api/v1/users/'.$super->id, [
                'active' => false,
                'reason_code' => 'employee_offboarding',
            ]);

        $response->assertStatus(403)
            ->assertExactJson(['message' => 'No autorizado.']);

        $this->assertTrue($super->fresh()->active);
        $this->assertSame(0, $this->eventosDelUsuario($super));
    }

    public function test_solicitud_mixta_con_desactivacion_se_rechaza_entera_sin_persistir_el_nombre(): void
    {
        $super = $this->superMasterActivo('super-mixto@lotto.com');
        $nombreOriginal = $super->name;

        $response = $this->actingAs($super, 'sanctum')
            ->putJson('/api/v1/users/'.$super->id, [
                'active' => false,
                'name' => 'Nombre Que No Debe Persistir',
                'reason_code' => 'employee_offboarding',
            ]);

        $response->assertStatus(403)
            ->assertExactJson(['message' => 'No autorizado.']);

        $persistido = $super->fresh();
        $this->assertSame($nombreOriginal, $persistido->name);
        $this->assertTrue($persistido->active);
        $this->assertSame(0, $this->eventosDelUsuario($super));
    }

    public function test_formas_inactivantes_alternas_de_active_tambien_se_rechazan(): void
    {
        $formas = [0, '0'];

        foreach ($formas as $indice => $valor) {
            $super = $this->superMasterActivo('super-forma-'.$indice.'@lotto.com');

            $response = $this->actingAs($super, 'sanctum')
                ->putJson('/api/v1/users/'.$super->id, [
                    'active' => $valor,
                    'reason_code' => 'employee_offboarding',
                ]);

            $response->assertStatus(403)
                ->assertExactJson(['message' => 'No autorizado.']);

            $this->assertTrue($super->fresh()->active, 'La forma inactivante '.var_export($valor, true).' no debe desactivar.');
            $this->assertSame(0, $this->eventosDelUsuario($super));
        }
    }

    public function test_desactivar_usuario_que_no_es_super_master_sigue_funcionando_con_su_auditoria(): void
    {
        $super = $this->superMasterActivo('super-actor@lotto.com');
        $objetivo = $this->masterDelArbolDe($super, 'master-objetivo@lotto.com');

        $response = $this->actingAs($super, 'sanctum')
            ->putJson('/api/v1/users/'.$objetivo->id, [
                'active' => false,
                'reason_code' => 'employee_offboarding',
            ]);

        $response->assertStatus(200);

        $this->assertFalse($objetivo->fresh()->active);
        $this->assertDatabaseHas('audit_events', [
            'action' => 'user.deactivated',
            'entity_type' => 'user',
            'entity_id' => $objetivo->id,
        ]);
    }

    public function test_editar_otros_campos_de_super_master_activo_sigue_funcionando(): void
    {
        $super = $this->superMasterActivo('super-edita@lotto.com');

        $response = $this->actingAs($super, 'sanctum')
            ->putJson('/api/v1/users/'.$super->id, ['name' => 'Super Master Renombrado']);

        $response->assertStatus(200);

        $persistido = $super->fresh();
        $this->assertSame('Super Master Renombrado', $persistido->name);
        $this->assertTrue($persistido->active);

        $response = $this->actingAs($super, 'sanctum')
            ->putJson('/api/v1/users/'.$super->id, [
                'active' => true,
                'name' => 'Super Master Renombrado Dos',
            ]);

        $response->assertStatus(200);

        $persistido = $super->fresh();
        $this->assertSame('Super Master Renombrado Dos', $persistido->name);
        $this->assertTrue($persistido->active);
        $this->assertDatabaseMissing('audit_events', [
            'action' => 'user.deactivated',
            'entity_id' => $super->id,
        ]);
    }

    public function test_denegaciones_que_no_son_desactivacion_de_super_master_conservan_su_respuesta(): void
    {
        $super = $this->superMasterActivo('super-intacto@lotto.com');
        $tercero = $this->masterDeOtroArbol('master-denegado@lotto.com');
        $objetivoNoSuper = $this->masterDelArbolDe($super, 'master-ajeno@lotto.com');

        // Desactivar fuera del alcance a un usuario que no es super_master:
        // sigue respondiendo con la denegación de la policy, sin cambios.
        $this->actingAs($tercero, 'sanctum')
            ->putJson('/api/v1/users/'.$objetivoNoSuper->id, [
                'active' => false,
                'reason_code' => 'employee_offboarding',
            ])
            ->assertStatus(403)
            ->assertJsonPath('message', 'This action is unauthorized.');

        $this->assertTrue($objetivoNoSuper->fresh()->active);

        // Editar a un super_master ajeno sin intención desactivante: misma
        // respuesta que hoy.
        $this->actingAs($tercero, 'sanctum')
            ->putJson('/api/v1/users/'.$super->id, ['name' => 'Intento de cambio'])
            ->assertStatus(403)
            ->assertJsonPath('message', 'This action is unauthorized.');

        $this->assertSame('Super Master de Prueba', $super->fresh()->name);
    }

    /**
     * Super_master activo con su entidad y operador: sin operador activo no
     * hay árbol y el alcance quedaría vacío.
     */
    private function superMasterActivo(string $email): User
    {
        $super = User::factory()->withRole('super_master')->create([
            'name' => 'Super Master de Prueba',
            'email' => $email,
            'active' => true,
        ]);

        $this->superEntityFor($super);

        return $super;
    }

    /**
     * Master de un árbol distinto al del super_master objetivo.
     */
    private function masterDeOtroArbol(string $email): User
    {
        $master = User::factory()->withRole('master')->create([
            'name' => 'Master de Otro Árbol',
            'email' => $email,
            'active' => true,
        ]);

        $entidad = Master::factory()->create([
            'super_master_id' => SuperMaster::factory(),
        ]);

        $this->vincularOperador($master, $entidad->id);

        return $master;
    }

    /**
     * Master del mismo árbol del super_master actor.
     */
    private function masterDelArbolDe(User $super, string $email): User
    {
        $master = User::factory()->withRole('master')->create([
            'name' => 'Master del Árbol del Actor',
            'email' => $email,
            'active' => true,
        ]);

        $entidad = Master::factory()->create([
            'super_master_id' => $this->superEntityFor($super)->id,
        ]);

        $this->vincularOperador($master, $entidad->id);

        return $master;
    }

    private function vincularOperador(User $user, int $entidadId): void
    {
        Operador::query()->create([
            'user_id' => $user->id,
            'entidad_tipo' => 'master',
            'entidad_id' => $entidadId,
            'active' => true,
        ]);

        $user->unsetRelation('operador');
    }

    /**
     * Eventos de auditoría del usuario: el rechazo no debe dejar ninguno.
     */
    private function eventosDelUsuario(User $user): int
    {
        return AuditEvent::query()
            ->where('entity_type', 'user')
            ->where('entity_id', $user->id)
            ->count();
    }
}
