<?php

namespace Tests\Feature;

use App\Models\Banca;
use App\Models\Master;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * `master_id` de una banca apunta a `masters.id` (entidad), no a `users.id`.
 * Un id que no existe en `masters` devuelve 422 en store y update.
 *
 * Toda banca tiene master: el alta exige un master efectivo, el update no
 * puede desvincular (`master_id: null` → 422) y la base rechaza la columna
 * nula o ausente.
 */
class BancaMasterIdTest extends TestCase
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

        return $master;
    }

    public function test_store_rechaza_master_id_que_no_es_entidad_master()
    {
        $response = $this->actingAs($this->superUser(), 'sanctum')
            ->postJson('/api/v1/bancas', [
                'name' => 'Banca Sin Master Valido',
                'code' => 'BMNV01',
                'master_id' => PHP_INT_MAX,
                'user_name' => 'Usuario Banca',
                'user_email' => 'banca-mnv@test.com',
                'user_password' => 'password123',
            ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors('master_id');

        $this->assertDatabaseMissing('bancas', ['code' => 'BMNV01']);
    }

    public function test_store_acepta_master_id_de_entidad_master()
    {
        $masterEntity = $this->masterEntityFor($this->masterUser());

        $response = $this->actingAs($this->superUser(), 'sanctum')
            ->postJson('/api/v1/bancas', [
                'name' => 'Banca Master Valido',
                'code' => 'BMV01',
                'master_id' => $masterEntity->id,
                'user_name' => 'Usuario Banca',
                'user_email' => 'banca-mv@test.com',
                'user_password' => 'password123',
            ]);

        $response->assertStatus(201)
            ->assertJsonPath('banca.master_id', $masterEntity->id);

        $this->assertDatabaseHas('bancas', ['code' => 'BMV01', 'master_id' => $masterEntity->id]);
    }

    public function test_update_rechaza_master_id_que_no_es_entidad_master()
    {
        $super = $this->superUser();
        $master = $this->masterEntityFor($this->masterUser());
        $banca = Banca::factory()->create(['active' => true, 'master_id' => $master->id]);

        $response = $this->actingAs($super, 'sanctum')
            ->putJson('/api/v1/bancas/'.$banca->id, ['master_id' => PHP_INT_MAX]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors('master_id');

        $this->assertSame($master->id, $banca->fresh()->master_id);
    }

    public function test_update_acepta_master_id_de_entidad_master()
    {
        $super = $this->superUser();
        $masterEntity = $this->masterEntityFor($this->masterUser());
        // La banca nace dentro del árbol del super_master sembrado: la
        // política pura prohíbe gestionar entidades de otro árbol (H10).
        $otroMaster = Master::factory()->create([
            'super_master_id' => $masterEntity->super_master_id,
        ]);
        $banca = Banca::factory()->create([
            'active' => true,
            'master_id' => $otroMaster->id,
        ]);

        $response = $this->actingAs($super, 'sanctum')
            ->putJson('/api/v1/bancas/'.$banca->id, ['master_id' => $masterEntity->id]);

        $response->assertStatus(200)
            ->assertJsonPath('master_id', $masterEntity->id);
    }

    public function test_store_rechaza_alta_sin_master_id()
    {
        $response = $this->actingAs($this->superUser(), 'sanctum')
            ->postJson('/api/v1/bancas', [
                'name' => 'Banca Sin Master',
                'code' => 'BSM01',
                'user_name' => 'Usuario Banca',
                'user_email' => 'banca-sm@test.com',
                'user_password' => 'password123',
            ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors('master_id');

        $this->assertDatabaseMissing('bancas', ['code' => 'BSM01']);
        $this->assertDatabaseMissing('users', ['email' => 'banca-sm@test.com']);
    }

    public function test_store_rechaza_alta_con_master_id_null()
    {
        $response = $this->actingAs($this->superUser(), 'sanctum')
            ->postJson('/api/v1/bancas', [
                'name' => 'Banca Master Nulo',
                'code' => 'BSM02',
                'master_id' => null,
                'user_name' => 'Usuario Banca',
                'user_email' => 'banca-sm-null@test.com',
                'user_password' => 'password123',
            ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors('master_id');

        $this->assertDatabaseMissing('bancas', ['code' => 'BSM02']);
        $this->assertDatabaseMissing('users', ['email' => 'banca-sm-null@test.com']);
    }

    public function test_store_rechaza_alta_de_creador_master_sin_entidad_master()
    {
        $creador = User::factory()->withRole('master')->create();

        $response = $this->actingAs($creador, 'sanctum')
            ->postJson('/api/v1/bancas', [
                'name' => 'Banca Creador Sin Entidad',
                'code' => 'BMS01',
                'user_name' => 'Usuario Banca',
                'user_email' => 'banca-ms@test.com',
                'user_password' => 'password123',
            ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors('master_id');

        $this->assertDatabaseMissing('bancas', ['code' => 'BMS01']);
        $this->assertDatabaseMissing('users', ['email' => 'banca-ms@test.com']);
    }

    public function test_store_creador_master_administra_su_entidad_aunque_omita_master_id()
    {
        $masterUser = $this->masterUser();
        $masterEntity = $this->masterEntityFor($masterUser);

        $response = $this->actingAs($masterUser, 'sanctum')
            ->postJson('/api/v1/bancas', [
                'name' => 'Banca Del Master',
                'code' => 'BDM01',
                'user_name' => 'Usuario Banca',
                'user_email' => 'banca-dm@test.com',
                'user_password' => 'password123',
            ]);

        $response->assertStatus(201)
            ->assertJsonPath('banca.master_id', $masterEntity->id);

        $this->assertDatabaseHas('bancas', ['code' => 'BDM01', 'master_id' => $masterEntity->id]);
    }

    public function test_update_rechaza_desvincular_con_master_id_null()
    {
        $super = $this->superUser();
        $master = $this->masterEntityFor($this->masterUser());
        $banca = Banca::factory()->create(['active' => true, 'master_id' => $master->id]);

        $response = $this->actingAs($super, 'sanctum')
            ->putJson('/api/v1/bancas/'.$banca->id, ['master_id' => null]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors('master_id');

        $this->assertSame($master->id, $banca->fresh()->master_id);
    }

    public function test_update_sin_master_id_deja_la_banca_intacta()
    {
        $super = $this->superUser();
        $master = $this->masterEntityFor($this->masterUser());
        $banca = Banca::factory()->create(['active' => true, 'master_id' => $master->id]);

        $response = $this->actingAs($super, 'sanctum')
            ->putJson('/api/v1/bancas/'.$banca->id, ['name' => 'Banca Renombrada']);

        $response->assertStatus(200);

        $this->assertSame($master->id, $banca->fresh()->master_id);
    }

    public function test_base_de_datos_rechaza_banca_sin_master_id()
    {
        try {
            DB::table('bancas')->insert([
                'name' => 'Banca Sin Master En Base',
                'code' => 'BSDB01',
                'active' => true,
            ]);

            $this->fail('La base aceptó una banca sin master_id.');
        } catch (QueryException) {
            // Rechazo esperado: la columna es NOT NULL.
        }

        $this->assertDatabaseMissing('bancas', ['code' => 'BSDB01']);
    }

    public function test_base_de_datos_rechaza_banca_con_master_id_null()
    {
        try {
            DB::table('bancas')->insert([
                'name' => 'Banca Master Nulo En Base',
                'code' => 'BSDB02',
                'master_id' => null,
                'active' => true,
            ]);

            $this->fail('La base aceptó una banca con master_id nulo.');
        } catch (QueryException) {
            // Rechazo esperado: la columna es NOT NULL.
        }

        $this->assertDatabaseMissing('bancas', ['code' => 'BSDB02']);
    }

    public function test_esquema_exige_master_id_y_no_permite_set_null()
    {
        $columna = DB::selectOne(
            "SELECT IS_NULLABLE FROM information_schema.columns
             WHERE table_schema = DATABASE()
               AND table_name = 'bancas'
               AND column_name = 'master_id'"
        );

        $this->assertNotNull($columna);
        $this->assertSame('NO', $columna->IS_NULLABLE);

        $reglas = DB::select(
            "SELECT DELETE_RULE FROM information_schema.referential_constraints
             WHERE constraint_schema = DATABASE()
               AND table_name = 'bancas'
               AND referenced_table_name = 'masters'"
        );

        $this->assertCount(1, $reglas);
        $this->assertNotSame('SET NULL', $reglas[0]->DELETE_RULE);
    }
}
