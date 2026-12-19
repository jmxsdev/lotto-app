<?php

namespace Tests\Feature;

use App\Models\Banca;
use App\Models\Master;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CatalogoDeEsquema;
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
    use CatalogoDeEsquema;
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
        $this->rechazarInserto(
            fn () => DB::table('bancas')->insert([
                'name' => 'Banca Sin Master En Base',
                'code' => 'BSDB01',
                'active' => true,
            ]),
            'rechazo_sin_master',
        );

        $this->assertDatabaseMissing('bancas', ['code' => 'BSDB01']);
    }

    public function test_base_de_datos_rechaza_banca_con_master_id_null()
    {
        $this->rechazarInserto(
            fn () => DB::table('bancas')->insert([
                'name' => 'Banca Master Nulo En Base',
                'code' => 'BSDB02',
                'master_id' => null,
                'active' => true,
            ]),
            'rechazo_master_nulo',
        );

        $this->assertDatabaseMissing('bancas', ['code' => 'BSDB02']);
    }

    /**
     * Ejecuta el inserto que la base debe rechazar y deja la transacción
     * utilizable: en PostgreSQL el rechazo aborta la transacción en curso y
     * las aserciones posteriores necesitan volver a un punto de control.
     */
    private function rechazarInserto(callable $inserto, string $puntoDeControl): void
    {
        DB::statement("SAVEPOINT {$puntoDeControl}");

        try {
            $inserto();
            $this->fail('La base aceptó una banca sin master_id.');
        } catch (QueryException) {
            // Rechazo esperado: la columna es NOT NULL.
            DB::statement("ROLLBACK TO SAVEPOINT {$puntoDeControl}");
        }
    }

    public function test_esquema_exige_master_id_y_no_permite_set_null()
    {
        $columna = DB::selectOne(
            'SELECT is_nullable AS is_nullable FROM information_schema.columns
             WHERE table_schema = ?
               AND table_name = ?
               AND column_name = ?',
            [$this->esquemaActual(), 'bancas', 'master_id']
        );

        $this->assertNotNull($columna);
        $this->assertSame('NO', $columna->is_nullable);

        // La tabla que declara la FK y la tabla referenciada se resuelven por
        // `key_column_usage` y `constraint_column_usage`: `referential_constraints`
        // no expone `table_name` ni `referenced_table_name` en PostgreSQL.
        $reglas = DB::select(
            'SELECT rc.delete_rule AS delete_rule
             FROM information_schema.referential_constraints rc
             INNER JOIN information_schema.key_column_usage kcu
                 ON kcu.constraint_name = rc.constraint_name
                AND kcu.constraint_schema = rc.constraint_schema
             INNER JOIN information_schema.constraint_column_usage ccu
                 ON ccu.constraint_name = rc.constraint_name
                AND ccu.constraint_schema = rc.constraint_schema
             WHERE rc.constraint_schema = ?
               AND kcu.table_name = ?
               AND ccu.table_name = ?',
            [$this->esquemaActual(), 'bancas', 'masters']
        );

        $this->assertCount(1, $reglas);
        $this->assertNotSame('SET NULL', $reglas[0]->delete_rule);
    }
}
