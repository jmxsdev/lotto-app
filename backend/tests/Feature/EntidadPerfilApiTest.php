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

    public function test_super_master_de_otro_arbol_no_puede_editar_el_perfil_de_un_super_master_ajeno(): void
    {
        $super = User::where('email', 'super@lotto.com')->firstOrFail();
        $superAjeno = $this->superEntityFor($this->superAjenoUser());

        $this->actingAs($super, 'sanctum')
            ->putJson("/api/v1/entidades/super_master/{$superAjeno->id}/perfil", [
                'contacto' => ['email' => 'ajeno@example.com'],
                'fiscal' => ['rif' => 'J-87654321-0'],
            ])
            ->assertStatus(403)
            ->assertJsonPath('message', 'No tienes permiso para editar esta entidad.');

        $this->assertDatabaseMissing('perfiles_entidad', [
            'entidad_tipo' => 'super_master',
            'entidad_id' => $superAjeno->id,
        ]);
        $this->assertDatabaseHas('super_masters', [
            'id' => $superAjeno->id,
            'name' => $superAjeno->name,
            'code' => $superAjeno->code,
        ]);
        $this->assertDatabaseMissing('audit_events', [
            'action' => 'entity.profile_updated',
            'entity_type' => 'super_master',
            'entity_id' => $superAjeno->id,
        ]);
    }

    public function test_super_master_edita_el_perfil_de_su_propio_super_master(): void
    {
        $super = User::where('email', 'super@lotto.com')->firstOrFail();
        $propio = $super->operador->entidad;

        $this->actingAs($super, 'sanctum')
            ->putJson("/api/v1/entidades/super_master/{$propio->id}/perfil", [
                'contacto' => [
                    'email' => 'super@example.com',
                    'telefono' => '0414-1234567',
                    'direccion' => 'Av. Principal',
                    'estado' => 'Zulia',
                    'municipio' => 'Maracaibo',
                ],
                'fiscal' => [
                    'rif' => 'J-12345678-9',
                    'razon_social' => 'Super Ejemplo, C.A.',
                    'pais' => 'VE',
                ],
            ])
            ->assertOk()
            ->assertJsonPath('perfil.contacto.email', 'super@example.com')
            ->assertJsonPath('perfil.fiscal.rif', 'J-12345678-9');

        $this->assertDatabaseHas('perfiles_entidad', [
            'entidad_tipo' => 'super_master',
            'entidad_id' => $propio->id,
        ]);
    }

    public function test_tipo_de_entidad_desconocido_404(): void
    {
        $master = User::where('email', 'master@lotto.com')->firstOrFail();

        $this->actingAs($master, 'sanctum')
            ->getJson('/api/v1/entidades/desconocida/1/perfil')
            ->assertStatus(404);
    }

    /**
     * Usuario super_master de un árbol distinto al sembrado, con su entidad
     * raíz y su operador activo.
     */
    private function superAjenoUser(): User
    {
        return User::factory()->withRole('super_master')->create([
            'email' => 'super-ajeno@lotto.com',
        ]);
    }
}
