<?php

namespace Tests\Feature;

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
            ->assertJsonCount(1)
            ->assertJsonPath('0.name', 'Master Test')
            ->assertJsonPath('0.user.email', 'master@lotto.com')
            ->assertJsonPath('0.bancas.0.code', 'BT001');
    }

    public function test_master_solo_ve_su_entidad(): void
    {
        $response = $this->actingAs($this->masterUser(), 'sanctum')
            ->getJson('/api/v1/masters');

        $response->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.name', 'Master Test');
    }

    public function test_rol_no_autorizado_no_lista_masters(): void
    {
        $banca = User::where('email', 'banca@lotto.com')->firstOrFail();
        $banca->assignRole('banca');

        $this->actingAs($banca, 'sanctum')
            ->getJson('/api/v1/masters')
            ->assertForbidden();
    }
}
