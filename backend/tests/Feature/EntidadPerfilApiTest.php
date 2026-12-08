<?php

namespace Tests\Feature;

use App\Models\Banca;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class EntidadPerfilApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    public function test_master_ve_el_perfil_de_su_banca(): void
    {
        $master = User::where('email', 'master@lotto.com')->firstOrFail();
        $banca = Banca::where('code', 'BT001')->firstOrFail();

        $response = $this->actingAs($master, 'sanctum')
            ->getJson("/api/v1/entidades/banca/{$banca->id}/perfil");

        $response->assertOk()
            ->assertJsonPath('entidad.tipo', 'banca')
            ->assertJsonPath('perfil.nombre', $banca->name)
            ->assertJsonPath('perfil.codigo', $banca->code)
            ->assertJsonStructure([
                'perfil' => [
                    'contacto' => ['email', 'telefono', 'direccion', 'estado', 'municipio'],
                    'fiscal' => ['rif', 'razon_social', 'direccion_fiscal', 'pais', 'regimen_fiscal'],
                ],
            ]);
    }

    public function test_banca_edita_su_perfil_y_sincroniza_legacy(): void
    {
        $bancaUser = User::where('email', 'banca@lotto.com')->firstOrFail();
        $banca = Banca::where('code', 'BT001')->firstOrFail();

        $response = $this->actingAs($bancaUser, 'sanctum')
            ->putJson("/api/v1/entidades/banca/{$banca->id}/perfil", [
                'contacto' => [
                    'email' => 'banca@example.com',
                    'telefono' => '0414-1234567',
                    'direccion' => 'Av. Principal',
                    'estado' => 'Zulia',
                    'municipio' => 'Maracaibo',
                ],
                'fiscal' => [
                    'rif' => 'J-12345678-9',
                    'razon_social' => 'Banca Ejemplo, C.A.',
                    'pais' => 'VE',
                ],
            ]);

        $response->assertOk()
            ->assertJsonPath('perfil.contacto.email', 'banca@example.com')
            ->assertJsonPath('perfil.fiscal.rif', 'J-12345678-9');

        $this->assertDatabaseHas('perfiles_entidad', [
            'entidad_tipo' => 'banca',
            'entidad_id' => $banca->id,
        ]);
        $this->assertSame('banca@example.com', $banca->fresh()->email);
        $this->assertSame('J-12345678-9', $banca->fresh()->rif);
    }

    public function test_perfil_invalido_422(): void
    {
        $bancaUser = User::where('email', 'banca@lotto.com')->firstOrFail();
        $banca = Banca::where('code', 'BT001')->firstOrFail();

        $this->actingAs($bancaUser, 'sanctum')
            ->putJson("/api/v1/entidades/banca/{$banca->id}/perfil", [
                'contacto' => ['email' => 'no-es-email'],
                'fiscal' => ['rif' => '123'],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['email', 'rif']);
    }

    public function test_banca_no_edita_el_perfil_de_otra_banca(): void
    {
        $bancaUser = User::where('email', 'banca@lotto.com')->firstOrFail();
        $propia = Banca::where('code', 'BT001')->firstOrFail();
        $otra = Banca::factory()->create(['master_id' => $propia->master_id]);

        $this->actingAs($bancaUser, 'sanctum')
            ->putJson("/api/v1/entidades/banca/{$otra->id}/perfil", [
                'contacto' => ['email' => 'otra@example.com'],
            ])
            ->assertStatus(403);
    }

    public function test_tipo_de_entidad_desconocido_404(): void
    {
        $master = User::where('email', 'master@lotto.com')->firstOrFail();

        $this->actingAs($master, 'sanctum')
            ->getJson('/api/v1/entidades/desconocida/1/perfil')
            ->assertStatus(404);
    }
}
