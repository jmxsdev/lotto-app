<?php

namespace Tests\Feature;

use App\Models\Banca;
use App\Models\Master;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * `master_id` de una banca apunta a `masters.id` (entidad), no a `users.id`.
 * Un id que no existe en `masters` devuelve 422 en store y update.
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
}
