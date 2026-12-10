<?php

namespace Tests\Feature;

use App\Models\Banca;
use App\Models\ConfiguracionEntidad;
use App\Models\Grupo;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class EntidadConfiguracionApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    public function test_master_ve_la_configuracion_efectiva_de_su_banca(): void
    {
        $master = User::where('email', 'master@lotto.com')->firstOrFail();
        $banca = Banca::where('code', 'BT001')->firstOrFail();

        $response = $this->actingAs($master, 'sanctum')
            ->getJson("/api/v1/entidades/banca/{$banca->id}/configuracion");

        $response->assertOk()
            ->assertJsonPath('entidad.tipo', 'banca')
            ->assertJsonStructure([
                'efectiva' => [
                    'monedas_permitidas' => ['valor', 'origen', 'limite_padre'],
                    'vigencia_premios' => ['valor', 'origen', 'limite_padre'],
                    'tiempo_eliminacion' => ['valor', 'origen', 'limite_padre'],
                ],
                'propios',
            ]);
    }

    public function test_banca_configura_su_tiempo_y_sincroniza_legacy(): void
    {
        $bancaUser = User::where('email', 'banca@lotto.com')->firstOrFail();
        $banca = Banca::where('code', 'BT001')->firstOrFail();

        $response = $this->actingAs($bancaUser, 'sanctum')
            ->putJson("/api/v1/entidades/banca/{$banca->id}/configuracion", [
                'valores' => [
                    'tiempo_eliminacion' => 5,
                    'monedas_permitidas' => ['bs' => true, 'usd' => false],
                ],
                'reason_code' => 'business_decision',
            ]);

        $response->assertOk()
            ->assertJsonPath('efectiva.tiempo_eliminacion.valor', 5)
            ->assertJsonPath('efectiva.tiempo_eliminacion.origen', 'propio');

        $this->assertDatabaseHas('configuraciones_entidad', [
            'entidad_tipo' => 'banca',
            'entidad_id' => $banca->id,
            'clave' => 'tiempo_eliminacion',
        ]);
        $this->assertSame(['bs' => true, 'usd' => false], $banca->fresh()->monedas_permitidas);
        $this->assertSame(5, $banca->fresh()->tiempo_eliminacion);
    }

    public function test_cascada_b_ajusta_override_legacy_de_la_banca(): void
    {
        $master = User::where('email', 'master@lotto.com')->firstOrFail();
        $banca = Banca::where('code', 'BT001')->firstOrFail();
        $banca->update(['vigencia_premios' => 30]);

        $this->actingAs($master, 'sanctum')
            ->putJson('/api/v1/entidades/master/'.$master->operador->entidad->id.'/configuracion', [
                'valores' => ['vigencia_premios' => 20],
                'reason_code' => 'business_decision',
            ])
            ->assertOk();

        $this->assertSame(20, (int) $banca->fresh()->vigencia_premios);
    }

    public function test_grupo_no_puede_habilitar_una_moneda_que_la_banca_no_permite(): void
    {
        $banca = Banca::where('code', 'BT001')->firstOrFail();
        $grupo = Grupo::where('code', 'GT001')->firstOrFail();
        $grupoUser = User::where('email', 'grupo@lotto.com')->firstOrFail();

        ConfiguracionEntidad::create([
            'entidad_tipo' => 'banca',
            'entidad_id' => $banca->id,
            'clave' => 'monedas_permitidas',
            'valor' => ['bs' => true, 'usd' => false],
        ]);

        $this->actingAs($grupoUser, 'sanctum')
            ->putJson("/api/v1/entidades/grupo/{$grupo->id}/configuracion", [
                'valores' => [
                    'monedas_permitidas' => ['bs' => true, 'usd' => true],
                ],
                'reason_code' => 'business_decision',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('monedas_permitidas');
    }

    public function test_banca_no_configura_otra_banca(): void
    {
        $bancaUser = User::where('email', 'banca@lotto.com')->firstOrFail();
        $propia = Banca::where('code', 'BT001')->firstOrFail();
        $otra = Banca::factory()->create(['master_id' => $propia->master_id]);

        $this->actingAs($bancaUser, 'sanctum')
            ->putJson("/api/v1/entidades/banca/{$otra->id}/configuracion", [
                'valores' => ['max_ventas_totales' => 10],
            ])
            ->assertStatus(403);
    }

    public function test_tipo_de_entidad_desconocido_404(): void
    {
        $master = User::where('email', 'master@lotto.com')->firstOrFail();

        $this->actingAs($master, 'sanctum')
            ->getJson('/api/v1/entidades/desconocida/1/configuracion')
            ->assertStatus(404);
    }
}
