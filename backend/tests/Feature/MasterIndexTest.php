<?php

namespace Tests\Feature;

use App\Models\Master;
use App\Models\Operador;
use App\Models\SuperMaster;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MasterIndexTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    private function superUser(): User
    {
        $super = User::where('email', 'super@lotto.com')->firstOrFail();
        $super->assignRole('super_master');

        return $super;
    }

    private function masterUser(): User
    {
        $master = User::where('email', 'master@lotto.com')->firstOrFail();
        $master->assignRole('master');

        return $master;
    }

    public function test_super_master_lista_entidades_master_con_operador_y_bancas(): void
    {
        $response = $this->actingAs($this->superUser(), 'sanctum')
            ->getJson('/api/v1/masters');

        $response->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Master Test')
            ->assertJsonPath('data.0.user.email', 'master@lotto.com')
            ->assertJsonPath('data.0.user_active', true)
            ->assertJsonPath('data.0.entity_active', true)
            ->assertJsonPath('data.0.bancas.0.code', 'BT001')
            ->assertJsonPath('total', 1);
    }

    public function test_master_solo_ve_su_entidad(): void
    {
        $response = $this->actingAs($this->masterUser(), 'sanctum')
            ->getJson('/api/v1/masters');

        $response->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Master Test');
    }

    public function test_rol_no_autorizado_no_lista_masters(): void
    {
        $banca = User::where('email', 'banca@lotto.com')->firstOrFail();
        $banca->assignRole('banca');

        $this->actingAs($banca, 'sanctum')
            ->getJson('/api/v1/masters')
            ->assertForbidden();
    }

    public function test_master_no_ve_entidades_de_otro_arbol(): void
    {
        $this->crearMasterAjeno();

        $response = $this->actingAs($this->masterUser(), 'sanctum')
            ->getJson('/api/v1/masters');

        // Hay dos entidades master en la base; el master solo ve la suya.
        $response->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Master Test')
            ->assertJsonPath('data.0.bancas.0.code', 'BT001');
    }

    public function test_super_master_ve_entidades_de_dos_arboles(): void
    {
        $this->crearMasterAjeno();

        $response = $this->actingAs($this->superUser(), 'sanctum')
            ->getJson('/api/v1/masters');

        $response->assertOk()->assertJsonCount(2, 'data');

        $nombres = collect($response->json('data'))->pluck('name');
        $this->assertTrue($nombres->contains('Master Test'));
        $this->assertTrue($nombres->contains('Master Ajeno'));
    }

    public function test_master_sin_entidad_no_lista_masters(): void
    {
        $master = User::factory()->withRole('master')->create();

        $this->actingAs($master, 'sanctum')
            ->getJson('/api/v1/masters')
            ->assertForbidden();
    }

    /**
     * Crea una segunda entidad master en otro árbol, con su propio operador.
     */
    private function crearMasterAjeno(): Master
    {
        $super = SuperMaster::factory()->create(['name' => 'Super Ajeno']);
        $master = Master::factory()->create([
            'super_master_id' => $super->id,
            'name' => 'Master Ajeno',
            'code' => 'M-AJENO',
        ]);

        $user = User::factory()->withRole('master')->create();

        Operador::create([
            'user_id' => $user->id,
            'entidad_tipo' => 'master',
            'entidad_id' => $master->id,
            'active' => true,
        ]);

        return $master;
    }
}
