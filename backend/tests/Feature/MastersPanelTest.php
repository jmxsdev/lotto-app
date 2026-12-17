<?php

namespace Tests\Feature;

use App\Models\AuditEvent;
use App\Models\Banca;
use App\Models\Master;
use App\Models\Operador;
use App\Models\SuperMaster;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

/**
 * PANEL MASTERS (work unit del PR 6, rama feat/jerarquia-agencias-f5).
 *
 * El panel necesita una página /masters donde el super_master lista a los
 * usuarios rol master (super bancas), crea masters y desvincula sus bancas.
 *
 * Contrato:
 * - GET /users?role=master filtra SOLO usuarios con rol master (intersección
 *   con el alcance jerárquico, nunca amplía).
 * - Cada master expone la relación `bancas` (bancas cuyo master_id = su id).
 * - Un master NO puede crear a otro master (el rol master solo lo asigna el
 *   super_master).
 * - Un master no ve a otros masters en el listado (no tiene banca_id).
 * - El filtro role con un valor inválido → 422.
 * - El super NO puede desvincular una banca de un master: `PUT /bancas/{id}`
 *   con `master_id: null` responde 422 y la banca conserva su master.
 *
 * F2-b: `POST /users role=master` crea, en una sola transacción, el usuario
 * con rol master, su entidad `masters` bajo el super del actor, su operador
 * y la auditoría `user.created`. Sin operador activo del actor no hay árbol:
 * el alta queda fail-closed (403).
 */
class MastersPanelTest extends TestCase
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

        return $master;
    }

    private function createMaster(string $email): User
    {
        $master = User::factory()->create(['email' => $email, 'active' => true]);
        $master->assignRole('master');
        $this->masterEntityFor($master);

        return $master;
    }

    private function payloadMaster(string $email): array
    {
        return [
            'user_name' => 'Master Nuevo',
            'user_email' => $email,
            'user_password' => 'password123',
            'role' => 'master',
            'active' => true,
        ];
    }

    public function test_super_master_lista_solo_usuarios_con_rol_master()
    {
        $this->createMaster('master-uno@test.com');
        $this->createMaster('master-dos@test.com');
        // Un usuario banca NO debe aparecer en el listado de masters
        Banca::factory()->create(['active' => true]);

        $response = $this->actingAs($this->superUser(), 'sanctum')
            ->getJson('/api/v1/users?role=master');

        $response->assertStatus(200);

        $emails = collect($response->json())->pluck('email');
        // Todos los masters (los 2 creados + master@lotto.com del seeder) están
        $this->assertTrue($emails->contains('master-uno@test.com'));
        $this->assertTrue($emails->contains('master-dos@test.com'));
        $this->assertTrue($emails->contains('master@lotto.com'));
        // Y ningún usuario de otro rol se filtra (no hay fuga)
        $this->assertFalse($emails->contains('banca@lotto.com'));
        $this->assertFalse($emails->contains('super@lotto.com'));
        $this->assertFalse($emails->contains('grupo@lotto.com'));
        $this->assertFalse($emails->contains('taquilla@lotto.com'));
    }

    /**
     * S1 + S5: el alta crea usuario, entidad `masters`, operador y auditoría
     * en una sola transacción, y el master aparece en el listado del super.
     */
    public function test_super_con_entidad_crea_master_con_entidad_operador_y_auditoria(): void
    {
        $super = $this->superUser();
        $superEntidad = $this->superEntityFor($super);

        $response = $this->actingAs($super, 'sanctum')
            ->postJson('/api/v1/users', $this->payloadMaster('master-creado@test.com'));

        $response->assertStatus(201)->assertJsonPath('role', 'master');
        $this->assertArrayNotHasKey('password', $response->json());

        $nuevo = User::where('email', 'master-creado@test.com')->firstOrFail();

        $this->assertSame(['master'], $nuevo->getRoleNames()->all());
        $this->assertSame($super->id, (int) $nuevo->created_by);
        $this->assertNull($nuevo->banca_id);
        $this->assertNull($nuevo->grupo_id);
        $this->assertNull($nuevo->agencia_id);
        $this->assertNull($nuevo->taquilla_id);

        $this->assertDatabaseHas('masters', [
            'super_master_id' => $superEntidad->id,
            'name' => 'Master Nuevo',
            'code' => 'M-'.$nuevo->id,
            'active' => true,
            'created_by' => $super->id,
        ]);

        $master = Master::where('code', 'M-'.$nuevo->id)->firstOrFail();

        $this->assertDatabaseHas('operadores', [
            'user_id' => $nuevo->id,
            'entidad_tipo' => 'master',
            'entidad_id' => $master->id,
            'active' => true,
        ]);

        $eventos = AuditEvent::query()
            ->where('action', 'user.created')
            ->where('entity_type', 'user')
            ->where('entity_id', $nuevo->id)
            ->get();

        $this->assertCount(1, $eventos);

        $evento = $eventos->first();
        $this->assertSame($super->id, $evento->actor_id);
        $this->assertSame(['master'], $evento->after['roles']);
        $this->assertArrayNotHasKey('password', $evento->after);

        $listado = $this->actingAs($super, 'sanctum')->getJson('/api/v1/masters');

        $listado->assertOk();

        $item = collect($listado->json('data'))->firstWhere('code', 'M-'.$nuevo->id);
        $this->assertNotNull($item);
        $this->assertSame('master-creado@test.com', $item['user']['email']);
        $this->assertTrue($item['user_active']);
        $this->assertTrue($item['entity_active']);
    }

    /**
     * S4: si la auditoría falla, no queda usuario, ni entidad, ni operador,
     * ni evento `user.created`.
     */
    public function test_post_users_master_rolls_back_total_si_falla_la_auditoria(): void
    {
        $super = $this->superUser();
        $this->superEntityFor($super);

        $usuariosAntes = User::count();
        $mastersAntes = Master::count();
        $operadoresAntes = Operador::count();
        $eventosAntes = AuditEvent::query()->where('action', 'user.created')->count();

        self::$failAudit = true;

        $response = $this->actingAs($super, 'sanctum')
            ->postJson('/api/v1/users', $this->payloadMaster('master-rollback@test.com'));

        $response->assertStatus(500);

        $this->assertDatabaseMissing('users', ['email' => 'master-rollback@test.com']);
        $this->assertDatabaseMissing('masters', ['name' => 'Master Nuevo']);
        $this->assertSame($usuariosAntes, User::count());
        $this->assertSame($mastersAntes, Master::count());
        $this->assertSame($operadoresAntes, Operador::count());
        $this->assertSame($eventosAntes, AuditEvent::query()->where('action', 'user.created')->count());
    }

    /**
     * S2: sin operador activo el super no tiene árbol y el alta queda 403.
     */
    public function test_super_sin_entidad_no_puede_crear_master(): void
    {
        $superSinEntidad = User::factory()->withRole('super_master')->create([
            'email' => 'super-sin-entidad@test.com',
        ]);

        $mastersAntes = Master::count();
        $operadoresAntes = Operador::count();

        $response = $this->actingAs($superSinEntidad, 'sanctum')
            ->postJson('/api/v1/users', $this->payloadMaster('master-huerfano@test.com'));

        $response->assertStatus(403);

        $this->assertDatabaseMissing('users', ['email' => 'master-huerfano@test.com']);
        $this->assertDatabaseMissing('masters', ['name' => 'Master Nuevo']);
        $this->assertSame($mastersAntes, Master::count());
        $this->assertSame($operadoresAntes, Operador::count());
    }

    /**
     * S1: el destino se deriva del actor; un `super_master_id` en el payload
     * se ignora y la entidad queda bajo el super del actor.
     */
    public function test_payload_con_super_master_id_ajeno_se_ignora(): void
    {
        $super = $this->superUser();
        $superEntidad = $this->superEntityFor($super);
        $superAjeno = SuperMaster::factory()->create(['name' => 'Super Ajeno']);

        $response = $this->actingAs($super, 'sanctum')->postJson('/api/v1/users', array_merge(
            $this->payloadMaster('master-ajeno@test.com'),
            ['super_master_id' => $superAjeno->id],
        ));

        $response->assertStatus(201);

        $nuevo = User::where('email', 'master-ajeno@test.com')->firstOrFail();

        $this->assertDatabaseHas('masters', [
            'code' => 'M-'.$nuevo->id,
            'super_master_id' => $superEntidad->id,
        ]);
        $this->assertDatabaseMissing('masters', [
            'code' => 'M-'.$nuevo->id,
            'super_master_id' => $superAjeno->id,
        ]);
    }

    /**
     * S3: un master no lleva vínculos `*_id` en `users`; su vínculo es el
     * operador.
     */
    public function test_post_users_master_con_banca_id_devuelve_422_sin_filas(): void
    {
        $super = $this->superUser();
        $this->superEntityFor($super);
        $banca = Banca::factory()->create(['active' => true]);

        $mastersAntes = Master::count();
        $operadoresAntes = Operador::count();

        $response = $this->actingAs($super, 'sanctum')->postJson('/api/v1/users', array_merge(
            $this->payloadMaster('master-con-banca@test.com'),
            ['banca_id' => $banca->id],
        ));

        $response->assertStatus(422)->assertJsonValidationErrors('banca_id');

        $this->assertDatabaseMissing('users', ['email' => 'master-con-banca@test.com']);
        $this->assertDatabaseMissing('masters', ['name' => 'Master Nuevo']);
        $this->assertSame($mastersAntes, Master::count());
        $this->assertSame($operadoresAntes, Operador::count());
    }

    /**
     * S3: el email único sigue rechazándose con 422 y sin filas nuevas.
     */
    public function test_post_users_master_con_email_duplicado_devuelve_422_sin_filas_nuevas(): void
    {
        $super = $this->superUser();
        $this->superEntityFor($super);

        $mastersAntes = Master::count();
        $operadoresAntes = Operador::count();

        $response = $this->actingAs($super, 'sanctum')
            ->postJson('/api/v1/users', $this->payloadMaster('master@lotto.com'));

        $response->assertStatus(422)->assertJsonValidationErrors('user_email');

        $this->assertSame(1, User::where('email', 'master@lotto.com')->count());
        $this->assertSame($mastersAntes, Master::count());
        $this->assertSame($operadoresAntes, Operador::count());
    }

    public function test_master_sin_bancas_expone_bancas_vacias()
    {
        $this->createMaster('master-solo@test.com');

        $response = $this->actingAs($this->superUser(), 'sanctum')
            ->getJson('/api/v1/users?role=master');

        $response->assertStatus(200);

        $master = collect($response->json())->firstWhere('email', 'master-solo@test.com');
        $this->assertNotNull($master);
        $this->assertArrayHasKey('bancas', $master);
        $this->assertCount(0, $master['bancas']);
    }

    public function test_master_con_banca_muestra_sus_bancas()
    {
        $master = $this->createMaster('master-con-banca@test.com');
        Banca::factory()->create(['name' => 'Banca del Master', 'master_id' => $this->masterEntityFor($master)->id, 'active' => true]);

        $response = $this->actingAs($this->superUser(), 'sanctum')
            ->getJson('/api/v1/users?role=master');

        $response->assertStatus(200);

        $masterJson = collect($response->json())->firstWhere('email', 'master-con-banca@test.com');
        $this->assertNotNull($masterJson);
        $this->assertCount(1, $masterJson['bancas']);
        $this->assertSame('Banca del Master', $masterJson['bancas'][0]['name']);
    }

    public function test_un_master_no_puede_crear_otro_master()
    {
        $response = $this->actingAs($this->masterUser(), 'sanctum')
            ->postJson('/api/v1/users', $this->payloadMaster('master-hijo@test.com'));

        $response->assertStatus(403);

        $this->assertDatabaseMissing('users', ['email' => 'master-hijo@test.com']);
    }

    public function test_un_master_no_ve_a_otros_masters_en_el_listado()
    {
        $this->createMaster('master-ajeno@test.com');

        $response = $this->actingAs($this->masterUser(), 'sanctum')
            ->getJson('/api/v1/users?role=master');

        $response->assertStatus(200);

        $emails = collect($response->json())->pluck('email');
        $this->assertFalse($emails->contains('master-ajeno@test.com'));
        // El master autenticado (sin banca_id) tampoco se ve a sí mismo en este filtro
        $this->assertFalse($emails->contains('master@lotto.com'));
    }

    public function test_master_no_ve_super_ni_otros_masters_en_el_listado_completo()
    {
        $this->createMaster('master-fuera@test.com');

        $response = $this->actingAs($this->masterUser(), 'sanctum')
            ->getJson('/api/v1/users');

        $response->assertStatus(200);

        $emails = collect($response->json())->pluck('email');

        // WU-1b: el master ve su subárbol y los usuarios que creó.
        $this->assertTrue($emails->contains('banca@lotto.com'));

        // Nunca super_master ni masters pares.
        $this->assertFalse($emails->contains('super@lotto.com'));
        $this->assertFalse($emails->contains('master-fuera@test.com'));
        $this->assertFalse($emails->contains('master@lotto.com'));
    }

    public function test_filtro_role_invalido_devuelve_422()
    {
        $response = $this->actingAs($this->superUser(), 'sanctum')
            ->getJson('/api/v1/users?role=rolinexistente');

        $response->assertStatus(422)
            ->assertJsonValidationErrors('role');
    }

    public function test_super_no_puede_desvincular_banca_de_un_master()
    {
        $master = $this->createMaster('master-desvincula@test.com');
        $masterEntity = $this->masterEntityFor($master);
        $banca = Banca::factory()->create(['master_id' => $masterEntity->id, 'active' => true]);

        $response = $this->actingAs($this->superUser(), 'sanctum')
            ->putJson('/api/v1/bancas/'.$banca->id, ['master_id' => null]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors('master_id');

        $this->assertSame($masterEntity->id, $banca->fresh()->master_id);

        // El master sigue mostrando esa banca
        $listado = $this->actingAs($this->superUser(), 'sanctum')
            ->getJson('/api/v1/users?role=master');
        $masterJson = collect($listado->json())->firstWhere('email', 'master-desvincula@test.com');
        $this->assertNotNull($masterJson);
        $this->assertCount(1, $masterJson['bancas']);
    }
}
