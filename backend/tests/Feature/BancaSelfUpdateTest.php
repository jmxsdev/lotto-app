<?php

namespace Tests\Feature;

use App\Models\Banca;
use App\Models\Master;
use App\Models\Operador;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Autogestión de la ficha propia de la banca.
 *
 * El rol `banca` edita datos de contacto y configuración; `code`, `master_id`
 * y `active` son inmutables, y no puede alternar ni eliminar su propia banca.
 */
class BancaSelfUpdateTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    /**
     * @return array{0: User, 1: Banca}
     */
    private function bancaPropia(): array
    {
        $masterUser = User::where('email', 'master@lotto.com')->firstOrFail();
        $master = Master::where('code', 'M-'.$masterUser->id)->firstOrFail();

        $banca = Banca::factory()->create([
            'master_id' => $master->id,
            'active' => true,
        ]);

        $user = User::factory()->create([
            'banca_id' => $banca->id,
            'active' => true,
        ]);
        $user->assignRole('banca');

        Operador::create([
            'user_id' => $user->id,
            'entidad_tipo' => 'banca',
            'entidad_id' => $banca->id,
            'active' => true,
        ]);

        return [$user, $banca];
    }

    public function test_banca_lista_solo_su_banca(): void
    {
        [$user, $banca] = $this->bancaPropia();

        $otra = Banca::factory()->create([
            'master_id' => $banca->master_id,
            'active' => true,
        ]);

        $response = $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/bancas');

        $response->assertOk();

        $ids = collect($response->json())->pluck('id')->all();

        $this->assertSame([$banca->id], $ids);
        $this->assertNotContains($otra->id, $ids);
    }

    public function test_banca_no_crea_bancas(): void
    {
        [$user] = $this->bancaPropia();

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/bancas', [
                'name' => 'Banca Nueva',
                'code' => 'BN001',
            ])
            ->assertStatus(403);
    }

    public function test_banca_edita_su_propia_ficha(): void
    {
        [$user, $banca] = $this->bancaPropia();

        $this->actingAs($user, 'sanctum')
            ->putJson('/api/v1/bancas/'.$banca->id, [
                'name' => 'Banca Renombrada',
                'rif' => 'J-12345678-9',
                'email' => 'banca@example.com',
                'telefono' => '0414-1234567',
                'direccion' => 'Av. Principal, Local 1',
                'estado' => 'Zulia',
                'municipio' => 'Maracaibo',
            ])
            ->assertOk()
            ->assertJsonPath('name', 'Banca Renombrada');

        $this->assertDatabaseHas('bancas', [
            'id' => $banca->id,
            'name' => 'Banca Renombrada',
            'rif' => 'J-12345678-9',
            'email' => 'banca@example.com',
        ]);
    }

    public function test_banca_no_cambia_code_master_id_ni_active(): void
    {
        [$user, $banca] = $this->bancaPropia();

        $payloads = [
            ['code' => 'OTRA01'],
            ['master_id' => $banca->master_id],
            ['active' => false],
        ];

        foreach ($payloads as $payload) {
            $this->actingAs($user, 'sanctum')
                ->putJson('/api/v1/bancas/'.$banca->id, $payload)
                ->assertStatus(403);
        }

        $this->assertDatabaseHas('bancas', [
            'id' => $banca->id,
            'code' => $banca->code,
            'master_id' => $banca->master_id,
            'active' => true,
        ]);
    }

    public function test_banca_no_alterna_su_estado(): void
    {
        [$user, $banca] = $this->bancaPropia();

        $this->actingAs($user, 'sanctum')
            ->patchJson('/api/v1/bancas/'.$banca->id.'/toggle', [
                'reason_code' => 'business_decision',
            ])
            ->assertStatus(403);

        $this->assertDatabaseHas('bancas', [
            'id' => $banca->id,
            'active' => true,
        ]);
    }

    public function test_banca_no_elimina_su_banca(): void
    {
        [$user, $banca] = $this->bancaPropia();

        $this->actingAs($user, 'sanctum')
            ->deleteJson('/api/v1/bancas/'.$banca->id, [
                'reason_code' => 'business_decision',
            ])
            ->assertStatus(403);

        $this->assertDatabaseHas('bancas', [
            'id' => $banca->id,
            'deleted_at' => null,
        ]);
    }
}
