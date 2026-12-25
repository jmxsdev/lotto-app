<?php

namespace Tests\Feature;

use App\Models\Agencia;
use App\Models\Banca;
use App\Models\ConfiguracionEntidad;
use App\Models\Grupo;
use App\Models\User;
use App\Services\ConfiguracionEntidadService;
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

    public function test_banca_configura_su_tiempo_y_guarda_override(): void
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

    public function test_cascada_ajusta_el_override_de_la_banca(): void
    {
        $master = User::where('email', 'master@lotto.com')->firstOrFail();
        $banca = Banca::where('code', 'BT001')->firstOrFail();
        $this->definirConfiguracion($banca, ['vigencia_premios' => 30]);

        $this->actingAs($master, 'sanctum')
            ->putJson('/api/v1/entidades/master/'.$master->operador->entidad->id.'/configuracion', [
                'valores' => ['vigencia_premios' => 20],
                'reason_code' => 'business_decision',
            ])
            ->assertOk();

        $this->assertSame(20, (int) $banca->fresh()->vigencia_premios);
    }

    public function test_edicion_de_banca_actualiza_la_configuracion_y_la_lectura_efectiva(): void
    {
        $bancaUser = User::where('email', 'banca@lotto.com')->firstOrFail();
        $banca = Banca::where('code', 'BT001')->firstOrFail();

        ConfiguracionEntidad::create([
            'entidad_tipo' => 'banca',
            'entidad_id' => $banca->id,
            'clave' => 'vigencia_premios',
            'valor' => 20,
        ]);

        $this->actingAs($bancaUser, 'sanctum')
            ->putJson('/api/v1/bancas/'.$banca->id, [
                'vigencia_premios' => 10,
                'reason_code' => 'business_decision',
            ])
            ->assertOk();

        $this->assertDatabaseHas('configuraciones_entidad', [
            'entidad_tipo' => 'banca',
            'entidad_id' => $banca->id,
            'clave' => 'vigencia_premios',
        ]);
        $this->assertSame(10, (int) ConfiguracionEntidad::where([
            'entidad_tipo' => 'banca',
            'entidad_id' => $banca->id,
            'clave' => 'vigencia_premios',
        ])->value('valor'));

        $config = app(ConfiguracionEntidadService::class)->obtener('banca', $banca->fresh());

        $this->assertSame(10, (int) $config['efectiva']['vigencia_premios']['valor']);
        $this->assertSame('propio', $config['efectiva']['vigencia_premios']['origen']);
    }

    public function test_banca_no_puede_superar_la_vigencia_efectiva_del_master(): void
    {
        $bancaUser = User::where('email', 'banca@lotto.com')->firstOrFail();
        $banca = Banca::where('code', 'BT001')->firstOrFail();
        $master = User::where('email', 'master@lotto.com')->firstOrFail();
        $masterEntity = $master->operador->entidad;

        ConfiguracionEntidad::create([
            'entidad_tipo' => 'master',
            'entidad_id' => $masterEntity->id,
            'clave' => 'vigencia_premios',
            'valor' => 20,
        ]);

        $original = $banca->vigencia_premios;

        $this->actingAs($bancaUser, 'sanctum')
            ->putJson('/api/v1/bancas/'.$banca->id, [
                'vigencia_premios' => 30,
                'reason_code' => 'business_decision',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('vigencia_premios');

        $this->assertSame($original, $banca->fresh()->vigencia_premios);
        $this->assertDatabaseMissing('configuraciones_entidad', [
            'entidad_tipo' => 'banca',
            'entidad_id' => $banca->id,
            'clave' => 'vigencia_premios',
        ]);
    }

    public function test_alta_de_banca_persiste_configuracion_y_la_lectura_efectiva(): void
    {
        $master = User::where('email', 'master@lotto.com')->firstOrFail();

        $this->actingAs($master, 'sanctum')
            ->postJson('/api/v1/bancas', [
                'name' => 'Banca Alta Config',
                'code' => 'BAC01',
                'monedas_permitidas' => ['bs' => true, 'usd' => false],
                'vigencia_premios' => 10,
                'tiempo_eliminacion' => 5,
                'user_name' => 'Banca Alta',
                'user_email' => 'banca-alta@lotto.com',
                'user_password' => 'password123',
                'reason_code' => 'business_decision',
            ])
            ->assertCreated();

        $banca = Banca::where('code', 'BAC01')->firstOrFail();

        $this->assertDatabaseHas('configuraciones_entidad', [
            'entidad_tipo' => 'banca',
            'entidad_id' => $banca->id,
            'clave' => 'vigencia_premios',
        ]);

        $config = app(ConfiguracionEntidadService::class)->obtener('banca', $banca);

        $this->assertSame(10, (int) $config['efectiva']['vigencia_premios']['valor']);
        $this->assertSame('propio', $config['efectiva']['vigencia_premios']['origen']);
        $this->assertSame(5, (int) $config['efectiva']['tiempo_eliminacion']['valor']);
        $this->assertSame(['bs' => true, 'usd' => false], $config['efectiva']['monedas_permitidas']['valor']);
    }

    public function test_alta_de_banca_no_puede_superar_la_vigencia_efectiva_del_master(): void
    {
        $master = User::where('email', 'master@lotto.com')->firstOrFail();
        $masterEntity = $master->operador->entidad;

        ConfiguracionEntidad::create([
            'entidad_tipo' => 'master',
            'entidad_id' => $masterEntity->id,
            'clave' => 'vigencia_premios',
            'valor' => 20,
        ]);

        $this->actingAs($master, 'sanctum')
            ->postJson('/api/v1/bancas', [
                'name' => 'Banca Alta Exceso',
                'code' => 'BAC02',
                'vigencia_premios' => 30,
                'user_name' => 'Banca Exceso',
                'user_email' => 'banca-exceso@lotto.com',
                'user_password' => 'password123',
                'reason_code' => 'business_decision',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('vigencia_premios');

        $this->assertDatabaseMissing('bancas', ['code' => 'BAC02']);
        $this->assertDatabaseMissing('configuraciones_entidad', [
            'entidad_tipo' => 'banca',
            'clave' => 'vigencia_premios',
        ]);
    }

    public function test_alta_de_grupo_no_puede_superar_la_vigencia_efectiva_de_la_banca(): void
    {
        $banca = Banca::where('code', 'BT001')->firstOrFail();
        $bancaUser = User::where('email', 'banca@lotto.com')->firstOrFail();

        ConfiguracionEntidad::create([
            'entidad_tipo' => 'banca',
            'entidad_id' => $banca->id,
            'clave' => 'vigencia_premios',
            'valor' => 20,
        ]);

        $this->actingAs($bancaUser, 'sanctum')
            ->postJson('/api/v1/grupos', [
                'name' => 'Grupo Alta Exceso',
                'code' => 'GAC02',
                'banca_id' => $banca->id,
                'vigencia_premios' => 30,
                'user_name' => 'Grupo Exceso',
                'user_email' => 'grupo-exceso-alta@lotto.com',
                'user_password' => 'password123',
                'reason_code' => 'business_decision',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('vigencia_premios');

        $this->assertDatabaseMissing('grupos', ['code' => 'GAC02']);
    }

    public function test_alta_de_taquilla_no_puede_superar_el_tiempo_efectivo_del_grupo(): void
    {
        $super = User::where('email', 'super@lotto.com')->firstOrFail();
        $grupo = Grupo::where('code', 'GT001')->firstOrFail();
        $agencia = Agencia::where('code', 'LT001')->firstOrFail();

        ConfiguracionEntidad::create([
            'entidad_tipo' => 'grupo',
            'entidad_id' => $grupo->id,
            'clave' => 'tiempo_eliminacion',
            'valor' => 10,
        ]);

        $this->actingAs($super, 'sanctum')
            ->postJson('/api/v1/taquillas', [
                'name' => 'Taquilla Alta Exceso',
                'code' => 'TAC02',
                'grupo_id' => $grupo->id,
                'agencia_id' => $agencia->id,
                'tiempo_eliminacion' => 15,
                'user_name' => 'Taquilla Exceso',
                'user_email' => 'taquilla-exceso-alta@lotto.com',
                'user_password' => 'password123',
                'reason_code' => 'business_decision',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('tiempo_eliminacion');

        $this->assertDatabaseMissing('taquillas', ['code' => 'TAC02']);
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

    public function test_super_master_de_otro_arbol_no_puede_actualizar_la_configuracion_de_un_super_master_ajeno(): void
    {
        $super = User::where('email', 'super@lotto.com')->firstOrFail();
        $superAjeno = $this->superEntityFor($this->superAjenoUser());

        $this->actingAs($super, 'sanctum')
            ->putJson("/api/v1/entidades/super_master/{$superAjeno->id}/configuracion", [
                'valores' => ['tiempo_eliminacion' => 5],
                'reason_code' => 'business_decision',
            ])
            ->assertStatus(403)
            ->assertJsonPath('message', 'No tienes permiso para configurar esta entidad.');

        $this->assertDatabaseMissing('configuraciones_entidad', [
            'entidad_tipo' => 'super_master',
            'entidad_id' => $superAjeno->id,
        ]);
        $this->assertDatabaseHas('super_masters', [
            'id' => $superAjeno->id,
            'name' => $superAjeno->name,
            'code' => $superAjeno->code,
        ]);
        $this->assertDatabaseMissing('audit_events', [
            'action' => 'entity.config_updated',
            'entity_type' => 'super_master',
            'entity_id' => $superAjeno->id,
        ]);
    }

    public function test_super_master_actualiza_la_configuracion_de_su_propio_super_master(): void
    {
        $super = User::where('email', 'super@lotto.com')->firstOrFail();
        $propio = $super->operador->entidad;

        $this->actingAs($super, 'sanctum')
            ->putJson("/api/v1/entidades/super_master/{$propio->id}/configuracion", [
                'valores' => ['tiempo_eliminacion' => 5],
                'reason_code' => 'business_decision',
            ])
            ->assertOk()
            ->assertJsonPath('efectiva.tiempo_eliminacion.valor', 5)
            ->assertJsonPath('efectiva.tiempo_eliminacion.origen', 'propio');

        $this->assertDatabaseHas('configuraciones_entidad', [
            'entidad_tipo' => 'super_master',
            'entidad_id' => $propio->id,
            'clave' => 'tiempo_eliminacion',
        ]);
    }

    public function test_tipo_de_entidad_desconocido_404(): void
    {
        $master = User::where('email', 'master@lotto.com')->firstOrFail();

        $this->actingAs($master, 'sanctum')
            ->getJson('/api/v1/entidades/desconocida/1/configuracion')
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
