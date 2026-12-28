<?php

namespace Tests\Feature;

use App\Models\Agencia;
use App\Models\Banca;
use App\Models\Grupo;
use App\Models\Juego;
use App\Models\JuegoLimite;
use App\Models\Master;
use App\Models\SuperMaster;
use App\Models\Taquilla;
use App\Models\User;
use App\Producto\PerfilLoteria;
use App\Support\Scope\AlcanceService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Tests\TestCase;

/**
 * Auditoría externa A5 — regla de negocio de límites por rol:
 * - taquilla NO gestiona límites (ni manage_limites ni endpoints de escritura);
 * - agencia SÍ gestiona su propio nodo agencia y sus taquillas, nunca
 *   ancestros (banca/grupo/master/super) ni otros locales/taquillas.
 */
final class R4PermisosLimitesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    private function agenciaUser(): User
    {
        $user = User::where('email', 'agencia@lotto.com')->firstOrFail();
        $user->assignRole('agencia');

        return $user;
    }

    private function taquillaUser(): User
    {
        $user = User::where('email', 'taquilla@lotto.com')->firstOrFail();
        $user->assignRole('taquilla');

        return $user;
    }

    private function local(): Agencia
    {
        return Agencia::where('code', 'LT001')->firstOrFail();
    }

    private function juegoNuevo(): Juego
    {
        return Juego::create([
            'name' => 'Juego Permisos Limites',
            'slug' => 'juego-permisos-'.uniqid(),
            'type' => 'animalitos',
            'active' => true,
        ]);
    }

    private function taquillaDe(Agencia $agencia, ?Grupo $grupo = null): Taquilla
    {
        $grupo ??= $agencia->grupo;

        return Taquilla::factory()->create([
            'grupo_id' => $grupo->id,
            'agencia_id' => $agencia->id,
            'active' => true,
        ]);
    }

    /**
     * @return array{0: Grupo, 1: Agencia, 2: Taquilla}
     */
    private function otroLocal(Grupo $grupoPropio): array
    {
        $otroGrupo = Grupo::factory()->create([
            'banca_id' => $grupoPropio->banca_id,
            'active' => true,
        ]);
        $otraAgencia = Agencia::factory()->create([
            'grupo_id' => $otroGrupo->id,
            'active' => true,
        ]);
        $otraTaquilla = Taquilla::factory()->create([
            'grupo_id' => $otroGrupo->id,
            'agencia_id' => $otraAgencia->id,
            'active' => true,
        ]);

        return [$otroGrupo, $otraAgencia, $otraTaquilla];
    }

    // ==================================================
    // AGENCIA: GESTIÓN DE SU NODO Y SUS TAQUILLAS
    // ==================================================

    public function test_agencia_configura_limite_de_su_agencia_y_de_su_taquilla(): void
    {
        $user = $this->agenciaUser();
        $local = $this->local();
        $taquilla = $this->taquillaDe($local);
        $juego = $this->juegoNuevo();

        $this->actingAs($user, 'sanctum')
            ->putJson('/api/v1/limites/'.$juego->id, [
                'entidad_tipo' => 'agencia',
                'entidad_id' => $local->id,
                'moneda' => 'bs',
                'limite_maximo' => 500,
            ])
            ->assertSuccessful();

        $this->assertDatabaseHas('juego_limites', [
            'juego_id' => $juego->id,
            'entidad_tipo' => 'agencia',
            'entidad_id' => $local->id,
            'moneda' => 'bs',
            'limite_maximo' => 500,
        ]);

        $this->actingAs($user, 'sanctum')
            ->putJson('/api/v1/limites/'.$juego->id, [
                'entidad_tipo' => 'taquilla',
                'entidad_id' => $taquilla->id,
                'moneda' => 'bs',
                'limite_maximo' => 300,
            ])
            ->assertSuccessful();

        $this->assertDatabaseHas('juego_limites', [
            'juego_id' => $juego->id,
            'entidad_tipo' => 'taquilla',
            'entidad_id' => $taquilla->id,
            'moneda' => 'bs',
            'limite_maximo' => 300,
        ]);
    }

    public function test_agencia_no_configura_limites_de_ancestros_ni_de_otro_local_o_taquilla(): void
    {
        $user = $this->agenciaUser();
        $local = $this->local();
        $grupo = $local->grupo;
        $banca = $grupo->banca;
        $otroGrupo = $this->otroLocal($grupo);
        [, $otraAgencia, $otraTaquilla] = $otroGrupo;
        $juego = $this->juegoNuevo();

        $blancos = [
            ['banca', (int) $banca->id],
            ['grupo', (int) $grupo->id],
            ['master', (int) Master::firstOrFail()->id],
            ['super_master', (int) SuperMaster::firstOrFail()->id],
            ['agencia', (int) $otraAgencia->id],
            ['taquilla', (int) $otraTaquilla->id],
        ];

        foreach ($blancos as [$tipo, $entidadId]) {
            $this->actingAs($user, 'sanctum')
                ->putJson('/api/v1/limites/'.$juego->id, [
                    'entidad_tipo' => $tipo,
                    'entidad_id' => $entidadId,
                    'moneda' => 'bs',
                    'limite_maximo' => 100,
                ])
                ->assertForbidden();

            $this->assertDatabaseMissing('juego_limites', [
                'juego_id' => $juego->id,
                'entidad_tipo' => $tipo,
                'entidad_id' => $entidadId,
                'moneda' => 'bs',
            ]);
        }
    }

    public function test_agencia_elimina_limite_de_su_agencia_y_taquilla_pero_no_de_otro_local(): void
    {
        $user = $this->agenciaUser();
        $local = $this->local();
        $taquilla = $this->taquillaDe($local);
        [, $otraAgencia] = $this->otroLocal($local->grupo);
        $juego = $this->juegoNuevo();

        $propioAgencia = JuegoLimite::create([
            'juego_id' => $juego->id,
            'entidad_tipo' => 'agencia',
            'entidad_id' => $local->id,
            'moneda' => 'bs',
            'limite_maximo' => 400,
        ]);
        $propiaTaquilla = JuegoLimite::create([
            'juego_id' => $juego->id,
            'entidad_tipo' => 'taquilla',
            'entidad_id' => $taquilla->id,
            'moneda' => 'bs',
            'limite_maximo' => 300,
        ]);
        $ajeno = JuegoLimite::create([
            'juego_id' => $juego->id,
            'entidad_tipo' => 'agencia',
            'entidad_id' => $otraAgencia->id,
            'moneda' => 'bs',
            'limite_maximo' => 200,
        ]);

        $this->actingAs($user, 'sanctum')
            ->deleteJson('/api/v1/limites/'.$propioAgencia->id, ['reason_code' => 'business_decision'])
            ->assertStatus(200);
        $this->assertDatabaseMissing('juego_limites', ['id' => $propioAgencia->id]);

        $this->actingAs($user, 'sanctum')
            ->deleteJson('/api/v1/limites/'.$propiaTaquilla->id, ['reason_code' => 'business_decision'])
            ->assertStatus(200);
        $this->assertDatabaseMissing('juego_limites', ['id' => $propiaTaquilla->id]);

        $this->actingAs($user, 'sanctum')
            ->deleteJson('/api/v1/limites/'.$ajeno->id, ['reason_code' => 'business_decision'])
            ->assertForbidden();
        $this->assertDatabaseHas('juego_limites', ['id' => $ajeno->id]);
    }

    // ==================================================
    // AGENCIA: BATCH POR SCOPE
    // ==================================================

    public function test_agencia_batch_scope_singular_agencia_aplica_a_su_agencia_y_sus_taquillas(): void
    {
        $user = $this->agenciaUser();
        $local = $this->local();
        $taquilla1 = $this->taquillaDe($local);
        $taquilla2 = $this->taquillaDe($local);
        [, $otraAgencia, $otraTaquilla] = $this->otroLocal($local->grupo);
        $juego = $this->juegoNuevo();

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/limites/batch', [
                'scope' => ['tipo' => 'agencia', 'id' => $local->id],
                'limites' => [
                    ['juego_id' => $juego->id, 'moneda' => 'bs', 'limite_maximo' => 400],
                ],
            ])
            ->assertStatus(201);

        $this->assertDatabaseHas('juego_limites', [
            'juego_id' => $juego->id,
            'entidad_tipo' => 'agencia',
            'entidad_id' => $local->id,
            'moneda' => 'bs',
            'limite_maximo' => 400,
        ]);

        foreach ([$taquilla1, $taquilla2] as $taquilla) {
            $this->assertDatabaseHas('juego_limites', [
                'juego_id' => $juego->id,
                'entidad_tipo' => 'taquilla',
                'entidad_id' => $taquilla->id,
                'moneda' => 'bs',
                'limite_maximo' => 400,
            ]);
        }

        foreach ([$otraAgencia->id, $otraTaquilla->id] as $ajenoId) {
            $this->assertDatabaseMissing('juego_limites', [
                'juego_id' => $juego->id,
                'entidad_tipo' => 'taquilla',
                'entidad_id' => $ajenoId,
                'moneda' => 'bs',
            ]);
        }

        $this->assertDatabaseMissing('juego_limites', [
            'juego_id' => $juego->id,
            'entidad_tipo' => 'agencia',
            'entidad_id' => $otraAgencia->id,
            'moneda' => 'bs',
        ]);

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/limites/batch', [
                'scope' => ['tipo' => 'agencia', 'id' => $otraAgencia->id],
                'limites' => [
                    ['juego_id' => $juego->id, 'moneda' => 'usd', 'limite_maximo' => 150],
                ],
            ])
            ->assertForbidden();

        $this->assertDatabaseMissing('juego_limites', [
            'juego_id' => $juego->id,
            'entidad_tipo' => 'agencia',
            'entidad_id' => $otraAgencia->id,
            'moneda' => 'usd',
        ]);
    }

    public function test_agencia_batch_scope_plural_agencias_solo_su_agencia(): void
    {
        $user = $this->agenciaUser();
        $local = $this->local();
        $taquilla = $this->taquillaDe($local);
        [, $otraAgencia] = $this->otroLocal($local->grupo);
        $juego = $this->juegoNuevo();

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/limites/batch', [
                'scope' => ['tipo' => 'agencias'],
                'limites' => [
                    ['juego_id' => $juego->id, 'moneda' => 'bs', 'limite_maximo' => 350],
                ],
            ])
            ->assertStatus(201);

        $this->assertDatabaseHas('juego_limites', [
            'juego_id' => $juego->id,
            'entidad_tipo' => 'agencia',
            'entidad_id' => $local->id,
            'moneda' => 'bs',
            'limite_maximo' => 350,
        ]);

        $this->assertDatabaseMissing('juego_limites', [
            'juego_id' => $juego->id,
            'entidad_tipo' => 'agencia',
            'entidad_id' => $otraAgencia->id,
            'moneda' => 'bs',
        ]);

        // El scope plural de agencias no incluye las taquillas.
        $this->assertDatabaseMissing('juego_limites', [
            'juego_id' => $juego->id,
            'entidad_tipo' => 'taquilla',
            'entidad_id' => $taquilla->id,
            'moneda' => 'bs',
        ]);
    }

    public function test_agencia_batch_scope_plural_taquillas_solo_sus_taquillas(): void
    {
        $user = $this->agenciaUser();
        $local = $this->local();
        $taquilla1 = $this->taquillaDe($local);
        $taquilla2 = $this->taquillaDe($local);
        [, $otraAgencia, $otraTaquilla] = $this->otroLocal($local->grupo);
        $juego = $this->juegoNuevo();

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/limites/batch', [
                'scope' => ['tipo' => 'taquillas'],
                'limites' => [
                    ['juego_id' => $juego->id, 'moneda' => 'bs', 'limite_maximo' => 250],
                ],
            ])
            ->assertStatus(201);

        foreach ([$taquilla1, $taquilla2] as $taquilla) {
            $this->assertDatabaseHas('juego_limites', [
                'juego_id' => $juego->id,
                'entidad_tipo' => 'taquilla',
                'entidad_id' => $taquilla->id,
                'moneda' => 'bs',
                'limite_maximo' => 250,
            ]);
        }

        $this->assertDatabaseMissing('juego_limites', [
            'juego_id' => $juego->id,
            'entidad_tipo' => 'taquilla',
            'entidad_id' => $otraTaquilla->id,
            'moneda' => 'bs',
        ]);

        $this->assertDatabaseMissing('juego_limites', [
            'juego_id' => $juego->id,
            'entidad_tipo' => 'agencia',
            'entidad_id' => $local->id,
            'moneda' => 'bs',
        ]);

        $this->assertDatabaseMissing('juego_limites', [
            'juego_id' => $juego->id,
            'entidad_tipo' => 'agencia',
            'entidad_id' => $otraAgencia->id,
            'moneda' => 'bs',
        ]);
    }

    // ==================================================
    // AGENCIA: LECTURA
    // ==================================================

    public function test_agencia_ve_limites_de_su_agencia_y_sus_taquillas(): void
    {
        $user = $this->agenciaUser();
        $local = $this->local();
        $taquilla = $this->taquillaDe($local);
        [, $otraAgencia, $otraTaquilla] = $this->otroLocal($local->grupo);
        $juego = $this->juegoNuevo();

        JuegoLimite::create([
            'juego_id' => $juego->id,
            'entidad_tipo' => 'agencia',
            'entidad_id' => $local->id,
            'moneda' => 'bs',
            'limite_maximo' => 450,
        ]);
        JuegoLimite::create([
            'juego_id' => $juego->id,
            'entidad_tipo' => 'taquilla',
            'entidad_id' => $taquilla->id,
            'moneda' => 'bs',
            'limite_maximo' => 350,
        ]);
        JuegoLimite::create([
            'juego_id' => $juego->id,
            'entidad_tipo' => 'agencia',
            'entidad_id' => $otraAgencia->id,
            'moneda' => 'bs',
            'limite_maximo' => 250,
        ]);
        JuegoLimite::create([
            'juego_id' => $juego->id,
            'entidad_tipo' => 'taquilla',
            'entidad_id' => $otraTaquilla->id,
            'moneda' => 'bs',
            'limite_maximo' => 150,
        ]);

        $response = $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/limites/'.$juego->id);

        $response->assertStatus(200);
        $filas = collect($response->json());

        $this->assertTrue($filas->contains(
            fn ($fila) => $fila['entidad_tipo'] === 'agencia' && (int) $fila['entidad_id'] === (int) $local->id
        ));
        $this->assertTrue($filas->contains(
            fn ($fila) => $fila['entidad_tipo'] === 'taquilla' && (int) $fila['entidad_id'] === (int) $taquilla->id
        ));
        $this->assertFalse($filas->contains(
            fn ($fila) => $fila['entidad_tipo'] === 'agencia' && (int) $fila['entidad_id'] === (int) $otraAgencia->id
        ));
        $this->assertFalse($filas->contains(
            fn ($fila) => $fila['entidad_tipo'] === 'taquilla' && (int) $fila['entidad_id'] === (int) $otraTaquilla->id
        ));

        $matrizAgencia = $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/limites?entidad_tipo=agencia&entidad_id='.$local->id);
        $matrizAgencia->assertStatus(200);
        $this->assertEquals(
            450.0,
            $matrizAgencia->json('data.limites.'.$juego->id.':bs.limite_maximo')
        );

        $matrizTaquilla = $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/limites?entidad_tipo=taquilla&entidad_id='.$taquilla->id);
        $matrizTaquilla->assertStatus(200);
        $this->assertEquals(
            350.0,
            $matrizTaquilla->json('data.limites.'.$juego->id.':bs.limite_maximo')
        );
    }

    // ==================================================
    // TAQUILLA: SIN GESTIÓN NI ESCRITURA
    // ==================================================

    public function test_taquilla_no_puede_configurar_ni_eliminar_limites(): void
    {
        $user = $this->taquillaUser();
        $taquilla = Taquilla::where('code', 'TT001')->firstOrFail();
        $juego = $this->juegoNuevo();

        $limite = JuegoLimite::create([
            'juego_id' => $juego->id,
            'entidad_tipo' => 'taquilla',
            'entidad_id' => $taquilla->id,
            'moneda' => 'bs',
            'limite_maximo' => 100,
        ]);

        $this->actingAs($user, 'sanctum')
            ->putJson('/api/v1/limites/'.$juego->id, [
                'entidad_tipo' => 'taquilla',
                'entidad_id' => $taquilla->id,
                'moneda' => 'bs',
                'limite_maximo' => 50,
            ])
            ->assertForbidden();

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/limites/batch', [
                'limites' => [
                    [
                        'juego_id' => $juego->id,
                        'entidad_tipo' => 'taquilla',
                        'entidad_id' => $taquilla->id,
                        'moneda' => 'bs',
                        'limite_maximo' => 50,
                    ],
                ],
            ])
            ->assertForbidden();

        $this->actingAs($user, 'sanctum')
            ->deleteJson('/api/v1/limites/'.$limite->id, ['reason_code' => 'business_decision'])
            ->assertForbidden();

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/limites/'.$juego->id)
            ->assertForbidden();

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/limites?entidad_tipo=taquilla&entidad_id='.$taquilla->id)
            ->assertForbidden();

        $this->assertDatabaseHas('juego_limites', [
            'id' => $limite->id,
            'limite_maximo' => 100,
        ]);
    }

    // ==================================================
    // ALCANCE DE GESTIÓN DE FILAS DE LÍMITE (puedeGestionarLimite)
    // ==================================================

    public function test_puede_gestionar_limite_agencia_solo_su_agencia_y_sus_taquillas(): void
    {
        $user = $this->agenciaUser();
        $local = $this->local();
        $taquilla = $this->taquillaDe($local);
        [, $otraAgencia, $otraTaquilla] = $this->otroLocal($local->grupo);
        $juego = $this->juegoNuevo();
        $servicio = app(AlcanceService::class);

        $limite = fn (string $tipo, int $id) => JuegoLimite::create([
            'juego_id' => $juego->id,
            'entidad_tipo' => $tipo,
            'entidad_id' => $id,
            'moneda' => 'bs',
            'limite_maximo' => 100,
        ]);

        $this->assertTrue($servicio->puedeGestionar($user, 'limite', $limite('agencia', (int) $local->id)));
        $this->assertTrue($servicio->puedeGestionar($user, 'limite', $limite('taquilla', (int) $taquilla->id)));

        $this->assertFalse($servicio->puedeGestionar($user, 'limite', $limite('agencia', (int) $otraAgencia->id)));
        $this->assertFalse($servicio->puedeGestionar($user, 'limite', $limite('taquilla', (int) $otraTaquilla->id)));
        $this->assertFalse($servicio->puedeGestionar($user, 'limite', $limite('banca', (int) $local->grupo->banca_id)));
        $this->assertFalse($servicio->puedeGestionar($user, 'limite', $limite('grupo', (int) $local->grupo_id)));
        $this->assertFalse($servicio->puedeGestionar($user, 'limite', $limite('master', (int) Master::firstOrFail()->id)));
        $this->assertFalse($servicio->puedeGestionar($user, 'limite', $limite('super_master', (int) SuperMaster::firstOrFail()->id)));
    }

    // ==================================================
    // MATRIZ DE PERMISOS
    // ==================================================

    public function test_matriz_de_permisos_agencia_gestiona_limites_y_taquilla_no(): void
    {
        $perfil = PerfilLoteria::crear();
        $capacidadesAgencia = $perfil->matriz->capacidadesDe('agencia');
        $capacidadesTaquilla = $perfil->matriz->capacidadesDe('taquilla');

        $this->assertContains('view_limites', $capacidadesAgencia);
        $this->assertContains('manage_limites', $capacidadesAgencia);
        $this->assertNotContains('view_limites', $capacidadesTaquilla);
        $this->assertNotContains('manage_limites', $capacidadesTaquilla);

        $agencia = $this->agenciaUser();
        $taquilla = $this->taquillaUser();

        $this->assertTrue(Gate::forUser($agencia)->allows('view_limites'));
        $this->assertTrue(Gate::forUser($agencia)->allows('manage_limites'));
        $this->assertFalse(Gate::forUser($taquilla)->allows('view_limites'));
        $this->assertFalse(Gate::forUser($taquilla)->allows('manage_limites'));
    }
}
