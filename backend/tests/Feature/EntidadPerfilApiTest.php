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
                    'rif' => 'J-30468971-3',
                    'razon_social' => 'Banca Ejemplo, C.A.',
                    'direccion_fiscal' => 'Av. Fiscal, Torre 2',
                    'pais' => 'VE',
                    'regimen_fiscal' => 'ordinario',
                ],
            ]);

        $response->assertOk()
            ->assertJsonPath('perfil.contacto.email', 'banca@example.com')
            ->assertJsonPath('perfil.fiscal.rif', 'J-30468971-3')
            ->assertJsonPath('perfil.fiscal.direccion_fiscal', 'Av. Fiscal, Torre 2')
            ->assertJsonPath('perfil.fiscal.pais', 'VE')
            ->assertJsonPath('perfil.fiscal.regimen_fiscal', 'ordinario');

        $this->assertDatabaseHas('perfiles_entidad', [
            'entidad_tipo' => 'banca',
            'entidad_id' => $banca->id,
        ]);
        $this->assertSame('banca@example.com', $banca->fresh()->email);
        $this->assertSame('J-30468971-3', $banca->fresh()->rif);
    }

    public function test_banca_consulta_direccion_fiscal_pais_y_regimen_fiscal_guardados(): void
    {
        $bancaUser = User::where('email', 'banca@lotto.com')->firstOrFail();
        $banca = Banca::where('code', 'BT001')->firstOrFail();

        $this->actingAs($bancaUser, 'sanctum')
            ->putJson("/api/v1/entidades/banca/{$banca->id}/perfil", [
                'contacto' => ['email' => 'fiscal@example.com'],
                'fiscal' => [
                    'rif' => 'J-30468971-3',
                    'razon_social' => 'Fiscal C.A.',
                    'direccion_fiscal' => 'Calle 7, Edificio 3',
                    'pais' => 'VE',
                    'regimen_fiscal' => 'especial',
                ],
            ])
            ->assertOk();

        $this->actingAs($bancaUser, 'sanctum')
            ->getJson("/api/v1/entidades/banca/{$banca->id}/perfil")
            ->assertOk()
            ->assertJsonPath('perfil.fiscal.razon_social', 'Fiscal C.A.')
            ->assertJsonPath('perfil.fiscal.direccion_fiscal', 'Calle 7, Edificio 3')
            ->assertJsonPath('perfil.fiscal.pais', 'VE')
            ->assertJsonPath('perfil.fiscal.regimen_fiscal', 'especial');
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

    public function test_rif_con_digito_verificador_incorrecto_da_422(): void
    {
        $bancaUser = User::where('email', 'banca@lotto.com')->firstOrFail();
        $banca = Banca::where('code', 'BT001')->firstOrFail();

        $this->actingAs($bancaUser, 'sanctum')
            ->putJson("/api/v1/entidades/banca/{$banca->id}/perfil", [
                'contacto' => ['email' => 'banca@example.com'],
                'fiscal' => ['rif' => 'J-30468971-4'],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('rif')
            ->assertJsonPath('errors.rif.0', 'El RIF no es válido.');

        $this->assertDatabaseMissing('perfiles_entidad', [
            'entidad_tipo' => 'banca',
            'entidad_id' => $banca->id,
        ]);
    }

    public function test_pais_fuera_del_catalogo_da_422(): void
    {
        $bancaUser = User::where('email', 'banca@lotto.com')->firstOrFail();
        $banca = Banca::where('code', 'BT001')->firstOrFail();

        $this->actingAs($bancaUser, 'sanctum')
            ->putJson("/api/v1/entidades/banca/{$banca->id}/perfil", [
                'contacto' => ['email' => 'banca@example.com'],
                'fiscal' => ['rif' => 'J-30468971-3', 'pais' => 'CO'],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('pais')
            ->assertJsonPath('errors.pais.0', 'El país no está permitido.');

        $this->assertDatabaseMissing('perfiles_entidad', [
            'entidad_tipo' => 'banca',
            'entidad_id' => $banca->id,
        ]);
    }

    public function test_regimen_fiscal_fuera_del_catalogo_da_422(): void
    {
        $bancaUser = User::where('email', 'banca@lotto.com')->firstOrFail();
        $banca = Banca::where('code', 'BT001')->firstOrFail();

        $this->actingAs($bancaUser, 'sanctum')
            ->putJson("/api/v1/entidades/banca/{$banca->id}/perfil", [
                'contacto' => ['email' => 'banca@example.com'],
                'fiscal' => ['rif' => 'J-30468971-3', 'regimen_fiscal' => 'inventado'],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('regimen_fiscal')
            ->assertJsonPath('errors.regimen_fiscal.0', 'El régimen fiscal no está permitido.');

        $this->assertDatabaseMissing('perfiles_entidad', [
            'entidad_tipo' => 'banca',
            'entidad_id' => $banca->id,
        ]);
    }

    public function test_direccion_fiscal_invalida_da_422(): void
    {
        $bancaUser = User::where('email', 'banca@lotto.com')->firstOrFail();
        $banca = Banca::where('code', 'BT001')->firstOrFail();

        $this->actingAs($bancaUser, 'sanctum')
            ->putJson("/api/v1/entidades/banca/{$banca->id}/perfil", [
                'contacto' => ['email' => 'banca@example.com'],
                'fiscal' => [
                    'rif' => 'J-30468971-3',
                    'direccion_fiscal' => str_repeat('x', 256),
                ],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('direccion_fiscal');

        $this->actingAs($bancaUser, 'sanctum')
            ->putJson("/api/v1/entidades/banca/{$banca->id}/perfil", [
                'contacto' => ['email' => 'banca@example.com'],
                'fiscal' => [
                    'rif' => 'J-30468971-3',
                    'direccion_fiscal' => "Av. Principal\x00",
                ],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('direccion_fiscal');

        $this->assertDatabaseMissing('perfiles_entidad', [
            'entidad_tipo' => 'banca',
            'entidad_id' => $banca->id,
        ]);
    }

    public function test_campo_fiscal_desconocido_da_422(): void
    {
        $bancaUser = User::where('email', 'banca@lotto.com')->firstOrFail();
        $banca = Banca::where('code', 'BT001')->firstOrFail();

        $this->actingAs($bancaUser, 'sanctum')
            ->putJson("/api/v1/entidades/banca/{$banca->id}/perfil", [
                'contacto' => ['email' => 'banca@example.com'],
                'fiscal' => [
                    'rif' => 'J-30468971-3',
                    'desconocido' => 'x',
                ],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('fiscal');
    }

    public function test_valor_fiscal_no_string_da_422(): void
    {
        $bancaUser = User::where('email', 'banca@lotto.com')->firstOrFail();
        $banca = Banca::where('code', 'BT001')->firstOrFail();

        $this->actingAs($bancaUser, 'sanctum')
            ->putJson("/api/v1/entidades/banca/{$banca->id}/perfil", [
                'contacto' => ['email' => 'banca@example.com'],
                'fiscal' => [
                    'rif' => 'J-30468971-3',
                    'pais' => ['VE'],
                ],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('fiscal.pais');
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
