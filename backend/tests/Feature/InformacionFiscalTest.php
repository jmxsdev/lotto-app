<?php

namespace Tests\Feature;

use App\Models\Agencia;
use App\Models\Banca;
use App\Models\Grupo;
use App\Models\Taquilla;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\JuegoAnimalitosSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * PR 2 — informacion-fiscal.
 *
 * Los controllers de banca, grupo y agencia aceptan y persisten los
 * campos fiscales opcionales; las respuestas GET los incluyen.
 */
class InformacionFiscalTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->seed(JuegoAnimalitosSeeder::class);
    }

    private function superUser(): User
    {
        $super = User::where('email', 'super@lotto.com')->first();
        $super->assignRole('super_master');

        return $super;
    }

    private function datosFiscales(string $prefijo): array
    {
        return [
            'rif' => 'J-12345678-1',
            'email' => "{$prefijo}@empresa.com",
            'telefono' => '+58-414-1234567',
            'direccion' => 'Av. Principal, Edif. Centro',
            'estado' => 'Zulia',
            'municipio' => 'Maracaibo',
        ];
    }

    public function test_fiscal_info_se_guarda_en_banca()
    {
        $response = $this->actingAs($this->superUser(), 'sanctum')
            ->postJson('/api/v1/bancas', array_merge([
                'name' => 'Banca Fiscal',
                'code' => 'BFISC',
                'master_id' => $this->masterIdParaSuper(),
                'user_name' => 'Usuario Banca Fiscal',
                'user_email' => 'banca-fiscal@lotto.com',
                'user_password' => 'password123',
            ], $this->datosFiscales('banca')));

        $response->assertStatus(201);

        $bancaId = $response->json('banca.id');
        $this->assertDatabaseHas('perfiles_entidad', [
            'entidad_tipo' => 'banca',
            'entidad_id' => $bancaId,
        ]);
        $perfil = Banca::findOrFail($bancaId);
        $this->assertSame('J-12345678-1', $perfil->rif);
        $this->assertSame('banca@empresa.com', $perfil->email);
        $this->assertSame('+58-414-1234567', $perfil->telefono);
        $this->assertSame('Av. Principal, Edif. Centro', $perfil->direccion);
        $this->assertSame('Zulia', $perfil->estado);
        $this->assertSame('Maracaibo', $perfil->municipio);

        // R5: los GET devuelven los campos fiscales
        $get = $this->actingAs($this->superUser(), 'sanctum')
            ->getJson('/api/v1/bancas/'.$bancaId);

        $get->assertStatus(200)
            ->assertJsonPath('rif', 'J-12345678-1')
            ->assertJsonPath('email', 'banca@empresa.com')
            ->assertJsonPath('estado', 'Zulia');
    }

    public function test_fiscal_info_se_guarda_en_grupo()
    {
        $banca = Banca::create(['name' => 'Banca Fiscal G', 'code' => 'BFISCG', 'active' => true, 'master_id' => $this->masterIdParaSuper()]);

        $response = $this->actingAs($this->superUser(), 'sanctum')
            ->postJson('/api/v1/grupos', array_merge([
                'name' => 'Grupo Fiscal',
                'code' => 'GFISC',
                'banca_id' => $banca->id,
                'user_name' => 'Usuario Grupo Fiscal',
                'user_email' => 'grupo-fiscal@lotto.com',
                'user_password' => 'password123',
            ], $this->datosFiscales('grupo')));

        $response->assertStatus(201);

        $grupo = Grupo::where('code', 'GFISC')->firstOrFail();
        $this->assertDatabaseHas('perfiles_entidad', [
            'entidad_tipo' => 'grupo',
            'entidad_id' => $grupo->id,
        ]);
        $this->assertSame('J-12345678-1', $grupo->rif);
        $this->assertSame('grupo@empresa.com', $grupo->email);
        $this->assertSame('+58-414-1234567', $grupo->telefono);
        $this->assertSame('Av. Principal, Edif. Centro', $grupo->direccion);
        $this->assertSame('Zulia', $grupo->estado);
        $this->assertSame('Maracaibo', $grupo->municipio);
    }

    public function test_fiscal_info_se_guarda_en_taquilla()
    {
        $banca = Banca::create(['name' => 'Banca Fiscal T', 'code' => 'BFISCT', 'active' => true, 'master_id' => $this->masterIdParaSuper()]);
        $grupo = Grupo::create(['name' => 'Grupo Fiscal T', 'code' => 'GFISCT', 'banca_id' => $banca->id, 'active' => true]);
        $local = Agencia::factory()->create(['grupo_id' => $grupo->id, 'active' => true]);

        $response = $this->actingAs($this->superUser(), 'sanctum')
            ->postJson('/api/v1/taquillas', array_merge([
                'name' => 'Agencia Fiscal',
                'code' => 'TFISC',
                'grupo_id' => $grupo->id,
                'agencia_id' => $local->id,
                'user_name' => 'Usuario Agencia Fiscal',
                'user_email' => 'taquilla-fiscal@lotto.com',
                'user_password' => 'password123',
            ], $this->datosFiscales('taquilla')));

        $response->assertStatus(201);

        $taquilla = Taquilla::where('code', 'TFISC')->firstOrFail();
        $this->assertDatabaseHas('perfiles_entidad', [
            'entidad_tipo' => 'taquilla',
            'entidad_id' => $taquilla->id,
        ]);
        $this->assertSame('J-12345678-1', $taquilla->rif);
        $this->assertSame('taquilla@empresa.com', $taquilla->email);
        $this->assertSame('+58-414-1234567', $taquilla->telefono);
        $this->assertSame('Av. Principal, Edif. Centro', $taquilla->direccion);
        $this->assertSame('Zulia', $taquilla->estado);
        $this->assertSame('Maracaibo', $taquilla->municipio);
    }
}
