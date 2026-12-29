<?php

namespace Tests\Feature;

use App\Models\Banca;
use App\Models\Grupo;
use App\Models\Juego;
use App\Models\JuegoLimite;
use App\Models\Taquilla;
use App\Models\User;
use App\Support\Scope\AlcanceService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * WU-3 (casos 6/7) — alcance de ESCRITURA de límites.
 *
 * La banca solo escribe a nivel de su propia banca y dentro de su subárbol
 * (sus grupos y las taquillas de esos grupos). Los datos de otra banca
 * reciben 403, y la autorización precede a la validación de restrictividad:
 * un actor fuera de alcance recibe 403, nunca 422 con datos del padre ajeno.
 */
class LimitesEscrituraScopeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    private function bancaUser(): User
    {
        $user = User::where('email', 'banca@lotto.com')->firstOrFail();
        $user->assignRole('banca');

        return $user;
    }

    private function masterUser(): User
    {
        $user = User::where('email', 'master@lotto.com')->firstOrFail();
        $user->assignRole('master');

        // El master administra la banca sembrada (BT001) y su subárbol.
        Banca::whereKey($this->bancaPropia()->id)
            ->update(['master_id' => app(AlcanceService::class)->masterIdDe($user)]);

        return $user;
    }

    private function bancaPropia(): Banca
    {
        return Banca::where('code', 'BT001')->firstOrFail();
    }

    private function grupoPropio(): Grupo
    {
        return Grupo::where('code', 'GT001')->firstOrFail();
    }

    private function taquillaPropia(): Taquilla
    {
        return Taquilla::where('code', 'TT001')->firstOrFail();
    }

    private function juego(): Juego
    {
        return Juego::where('slug', 'lotto-activo')->firstOrFail();
    }

    /** @return array{0: Banca, 1: Grupo, 2: Taquilla} */
    private function jerarquiaAjena(): array
    {
        $banca = Banca::factory()->create(['active' => true]);
        $grupo = Grupo::factory()->create(['banca_id' => $banca->id, 'active' => true]);
        $taquilla = Taquilla::factory()->create(['grupo_id' => $grupo->id, 'active' => true]);

        return [$banca, $grupo, $taquilla];
    }

    private function fijarMaximoBanca(Banca $banca, float $maximo): void
    {
        JuegoLimite::updateOrCreate(
            [
                'juego_id' => $this->juego()->id,
                'entidad_tipo' => 'banca',
                'entidad_id' => $banca->id,
                'moneda' => 'bs',
            ],
            ['limite_maximo' => $maximo]
        );
    }

    // ==================================================
    // ESCRITURA DENTRO DEL SUBÁRBOL PROPIO
    // ==================================================

    public function test_banca_escribe_en_su_propio_grupo_y_taquilla(): void
    {
        $user = $this->bancaUser();
        $banca = $this->bancaPropia();
        $grupo = $this->grupoPropio();
        $taquilla = $this->taquillaPropia();
        $juego = $this->juego();

        $this->actingAs($user, 'sanctum')
            ->putJson('/api/v1/limites/'.$juego->id, [
                'entidad_tipo' => 'grupo',
                'entidad_id' => $grupo->id,
                'moneda' => 'bs',
                'limite_maximo' => 1000,
            ])
            ->assertSuccessful();

        $this->assertDatabaseHas('juego_limites', [
            'juego_id' => $juego->id,
            'entidad_tipo' => 'grupo',
            'entidad_id' => $grupo->id,
            'moneda' => 'bs',
            'limite_maximo' => 1000,
        ]);

        $this->actingAs($user, 'sanctum')
            ->putJson('/api/v1/limites/'.$juego->id, [
                'entidad_tipo' => 'taquilla',
                'entidad_id' => $taquilla->id,
                'moneda' => 'bs',
                'limite_maximo' => 900,
            ])
            ->assertSuccessful();

        $this->assertDatabaseHas('juego_limites', [
            'juego_id' => $juego->id,
            'entidad_tipo' => 'taquilla',
            'entidad_id' => $taquilla->id,
            'moneda' => 'bs',
            'limite_maximo' => 900,
        ]);
    }

    public function test_banca_escribe_en_su_propia_banca(): void
    {
        $user = $this->bancaUser();
        $banca = $this->bancaPropia();
        $juego = $this->juego();

        $this->actingAs($user, 'sanctum')
            ->putJson('/api/v1/limites/'.$juego->id, [
                'entidad_tipo' => 'banca',
                'entidad_id' => $banca->id,
                'moneda' => 'bs',
                'limite_maximo' => 5000,
            ])
            ->assertSuccessful();

        $this->assertDatabaseHas('juego_limites', [
            'juego_id' => $juego->id,
            'entidad_tipo' => 'banca',
            'entidad_id' => $banca->id,
            'moneda' => 'bs',
            'limite_maximo' => 5000,
        ]);
    }

    // ==================================================
    // MASTER: BANCA ADMINISTRADA Y CADENA COHERENTE
    // ==================================================

    public function test_master_escribe_en_su_propio_grupo_y_taquilla(): void
    {
        $user = $this->masterUser();
        $banca = $this->bancaPropia();
        $grupo = $this->grupoPropio();
        $taquilla = $this->taquillaPropia();
        $juego = $this->juego();

        $this->actingAs($user, 'sanctum')
            ->putJson('/api/v1/limites/'.$juego->id, [
                'entidad_tipo' => 'grupo',
                'entidad_id' => $grupo->id,
                'moneda' => 'bs',
                'limite_maximo' => 1000,
            ])
            ->assertSuccessful();

        $this->assertDatabaseHas('juego_limites', [
            'juego_id' => $juego->id,
            'entidad_tipo' => 'grupo',
            'entidad_id' => $grupo->id,
            'moneda' => 'bs',
            'limite_maximo' => 1000,
        ]);

        $this->actingAs($user, 'sanctum')
            ->putJson('/api/v1/limites/'.$juego->id, [
                'entidad_tipo' => 'taquilla',
                'entidad_id' => $taquilla->id,
                'moneda' => 'bs',
                'limite_maximo' => 900,
            ])
            ->assertSuccessful();

        $this->assertDatabaseHas('juego_limites', [
            'juego_id' => $juego->id,
            'entidad_tipo' => 'taquilla',
            'entidad_id' => $taquilla->id,
            'moneda' => 'bs',
            'limite_maximo' => 900,
        ]);
    }

    public function test_master_con_grupo_de_otra_banca_403_sin_persistir(): void
    {
        [, $otroGrupo] = $this->jerarquiaAjena();

        $this->actingAs($this->masterUser(), 'sanctum')
            ->putJson('/api/v1/limites/'.$this->juego()->id, [
                'entidad_tipo' => 'grupo',
                'entidad_id' => $otroGrupo->id,
                'moneda' => 'bs',
                'limite_maximo' => 1234,
            ])
            ->assertForbidden();

        $this->assertDatabaseMissing('juego_limites', [
            'juego_id' => $this->juego()->id,
            'entidad_tipo' => 'grupo',
            'entidad_id' => $otroGrupo->id,
            'moneda' => 'bs',
            'limite_maximo' => 1234,
        ]);
    }

    public function test_master_con_taquilla_de_otra_banca_403_sin_persistir(): void
    {
        [, , $taquillaAjena] = $this->jerarquiaAjena();

        $this->actingAs($this->masterUser(), 'sanctum')
            ->putJson('/api/v1/limites/'.$this->juego()->id, [
                'entidad_tipo' => 'taquilla',
                'entidad_id' => $taquillaAjena->id,
                'moneda' => 'bs',
                'limite_maximo' => 1234,
            ])
            ->assertForbidden();

        $this->assertDatabaseMissing('juego_limites', [
            'juego_id' => $this->juego()->id,
            'entidad_tipo' => 'taquilla',
            'entidad_id' => $taquillaAjena->id,
            'moneda' => 'bs',
            'limite_maximo' => 1234,
        ]);
    }

    public function test_batch_master_rechaza_grupo_de_otra_banca_sin_persistir(): void
    {
        [, $otroGrupo] = $this->jerarquiaAjena();
        $banca = $this->bancaPropia();
        $juego = $this->juego();

        $response = $this->actingAs($this->masterUser(), 'sanctum')
            ->postJson('/api/v1/limites/batch', [
                'limites' => [
                    [
                        'juego_id' => $juego->id,
                        'entidad_tipo' => 'banca',
                        'entidad_id' => $banca->id,
                        'moneda' => 'bs',
                        'limite_maximo' => 321,
                    ],
                    [
                        // Banca propia + grupo ajeno: cadena incoherente que
                        // el helper debe rechazar antes de la transacción.
                        'juego_id' => $juego->id,
                        'entidad_tipo' => 'grupo',
                        'entidad_id' => $otroGrupo->id,
                        'moneda' => 'bs',
                        'limite_maximo' => 222,
                    ],
                ],
            ]);

        $response->assertForbidden();

        // 403 antes de la transacción: ni siquiera el ítem propio se escribe.
        $this->assertDatabaseMissing('juego_limites', [
            'juego_id' => $juego->id,
            'entidad_tipo' => 'banca',
            'entidad_id' => $banca->id,
            'moneda' => 'bs',
            'limite_maximo' => 321,
        ]);
    }

    public function test_master_fuera_de_alcance_con_restrictividad_invalida_403_no_422(): void
    {
        [$otraBanca, $otroGrupo] = $this->jerarquiaAjena();
        // El padre ajeno existe con max 500: el payload (max 900) violaría
        // la restrictividad si se validara antes de autorizar.
        $this->fijarMaximoBanca($otraBanca, 500);

        $response = $this->actingAs($this->masterUser(), 'sanctum')
            ->putJson('/api/v1/limites/'.$this->juego()->id, [
                'entidad_tipo' => 'grupo',
                'entidad_id' => $otroGrupo->id,
                'moneda' => 'bs',
                'limite_maximo' => 900,
            ]);

        $response->assertForbidden();

        $this->assertDatabaseMissing('juego_limites', [
            'juego_id' => $this->juego()->id,
            'entidad_tipo' => 'grupo',
            'entidad_id' => $otroGrupo->id,
            'moneda' => 'bs',
            'limite_maximo' => 900,
        ]);
    }

    // ==================================================
    // SUBÁRBOL AJENO → 403
    // ==================================================

    public function test_banca_con_grupo_de_otra_banca_403(): void
    {
        [, $otroGrupo] = $this->jerarquiaAjena();

        $this->actingAs($this->bancaUser(), 'sanctum')
            ->putJson('/api/v1/limites/'.$this->juego()->id, [
                'entidad_tipo' => 'grupo',
                'entidad_id' => $otroGrupo->id,
                'moneda' => 'bs',
                'limite_maximo' => 1234,
            ])
            ->assertForbidden();

        $this->assertDatabaseMissing('juego_limites', [
            'juego_id' => $this->juego()->id,
            'entidad_tipo' => 'grupo',
            'entidad_id' => $otroGrupo->id,
            'moneda' => 'bs',
            'limite_maximo' => 1234,
        ]);
    }

    public function test_banca_sobre_otra_banca_403(): void
    {
        [$otraBanca] = $this->jerarquiaAjena();

        $this->actingAs($this->bancaUser(), 'sanctum')
            ->putJson('/api/v1/limites/'.$this->juego()->id, [
                'entidad_tipo' => 'banca',
                'entidad_id' => $otraBanca->id,
                'moneda' => 'bs',
                'limite_maximo' => 1234,
            ])
            ->assertForbidden();
    }

    public function test_banca_escribe_taquilla_de_otro_grupo_propio_y_rechaza_la_ajena(): void
    {
        $user = $this->bancaUser();
        $banca = $this->bancaPropia();
        $juego = $this->juego();

        // Misma banca, otro grupo: la taquilla está en su subárbol y la
        // puede escribir (la coherencia de cadena legacy ya no aplica:
        // el payload genérico nombra una sola entidad).
        $otroGrupoPropio = Grupo::factory()->create(['banca_id' => $banca->id, 'active' => true]);
        $taquillaOtroGrupo = Taquilla::factory()->create([
            'grupo_id' => $otroGrupoPropio->id,
            'active' => true,
        ]);

        $this->actingAs($user, 'sanctum')
            ->putJson('/api/v1/limites/'.$juego->id, [
                'entidad_tipo' => 'taquilla',
                'entidad_id' => $taquillaOtroGrupo->id,
                'moneda' => 'bs',
                'limite_maximo' => 900,
            ])
            ->assertSuccessful();

        $this->assertDatabaseHas('juego_limites', [
            'juego_id' => $juego->id,
            'entidad_tipo' => 'taquilla',
            'entidad_id' => $taquillaOtroGrupo->id,
            'moneda' => 'bs',
            'limite_maximo' => 900,
        ]);

        // Taquilla de otra banca (aunque se indique el grupo correcto).
        [, $grupoAjeno, $taquillaAjena] = $this->jerarquiaAjena();

        $this->actingAs($user, 'sanctum')
            ->putJson('/api/v1/limites/'.$juego->id, [
                'entidad_tipo' => 'taquilla',
                'entidad_id' => $taquillaAjena->id,
                'moneda' => 'bs',
                'limite_maximo' => 900,
            ])
            ->assertForbidden();
    }

    public function test_batch_rechaza_item_de_otra_banca_sin_persistir(): void
    {
        [$otraBanca] = $this->jerarquiaAjena();
        $banca = $this->bancaPropia();
        $juego = $this->juego();

        $response = $this->actingAs($this->bancaUser(), 'sanctum')
            ->postJson('/api/v1/limites/batch', [
                'limites' => [
                    [
                        'juego_id' => $juego->id,
                        'entidad_tipo' => 'banca',
                        'entidad_id' => $banca->id,
                        'moneda' => 'bs',
                        'limite_maximo' => 321,
                    ],
                    [
                        'juego_id' => $juego->id,
                        'entidad_tipo' => 'banca',
                        'entidad_id' => $otraBanca->id,
                        'moneda' => 'bs',
                        'limite_maximo' => 400,
                    ],
                ],
            ]);

        $response->assertForbidden();

        // 403 antes de la transacción: ni siquiera el ítem propio se escribe.
        $this->assertDatabaseMissing('juego_limites', [
            'juego_id' => $juego->id,
            'entidad_tipo' => 'banca',
            'entidad_id' => $banca->id,
            'moneda' => 'bs',
            'limite_maximo' => 321,
        ]);
    }

    public function test_actor_fuera_de_alcance_con_restrictividad_invalida_403_no_422(): void
    {
        [$otraBanca, $otroGrupo] = $this->jerarquiaAjena();
        // El padre ajeno existe con max 500: el payload (max 900) violaría
        // la restrictividad si se validara antes de autorizar.
        $this->fijarMaximoBanca($otraBanca, 500);

        $response = $this->actingAs($this->bancaUser(), 'sanctum')
            ->putJson('/api/v1/limites/'.$this->juego()->id, [
                'entidad_tipo' => 'grupo',
                'entidad_id' => $otroGrupo->id,
                'moneda' => 'bs',
                'limite_maximo' => 900,
            ]);

        $response->assertForbidden();

        $this->assertDatabaseMissing('juego_limites', [
            'juego_id' => $this->juego()->id,
            'entidad_tipo' => 'grupo',
            'entidad_id' => $otroGrupo->id,
            'moneda' => 'bs',
            'limite_maximo' => 900,
        ]);
    }

    public function test_actor_en_alcance_con_restrictividad_invalida_422(): void
    {
        $banca = $this->bancaPropia();
        $grupo = $this->grupoPropio();
        $this->fijarMaximoBanca($banca, 500);

        $response = $this->actingAs($this->bancaUser(), 'sanctum')
            ->putJson('/api/v1/limites/'.$this->juego()->id, [
                'entidad_tipo' => 'grupo',
                'entidad_id' => $grupo->id,
                'moneda' => 'bs',
                'limite_maximo' => 900,
            ]);

        $response->assertStatus(422);

        $this->assertDatabaseMissing('juego_limites', [
            'juego_id' => $this->juego()->id,
            'entidad_tipo' => 'grupo',
            'entidad_id' => $grupo->id,
            'moneda' => 'bs',
            'limite_maximo' => 900,
        ]);
    }

    // ==================================================
    // SUPER_MASTER DE OTRO ÁRBOL → 403
    // ==================================================

    public function test_super_master_de_otro_arbol_no_puede_crear_limites_para_un_super_master_ajeno(): void
    {
        $super = User::where('email', 'super@lotto.com')->firstOrFail();
        $superAjeno = $this->superEntityFor($this->superAjenoUser());
        $juego = $this->juego();

        $this->actingAs($super, 'sanctum')
            ->putJson('/api/v1/limites/'.$juego->id, [
                'entidad_tipo' => 'super_master',
                'entidad_id' => $superAjeno->id,
                'moneda' => 'bs',
                'limite_maximo' => 1234,
            ])
            ->assertStatus(403)
            ->assertJsonPath('message', 'No tienes acceso a esta entidad.');

        $this->assertDatabaseMissing('juego_limites', [
            'juego_id' => $juego->id,
            'entidad_tipo' => 'super_master',
            'entidad_id' => $superAjeno->id,
        ]);
        $this->assertDatabaseMissing('audit_events', ['action' => 'game.limits_updated']);
    }

    public function test_super_master_de_otro_arbol_no_puede_crear_limites_en_lote_con_scope_de_super_master_ajeno(): void
    {
        $super = User::where('email', 'super@lotto.com')->firstOrFail();
        $superAjeno = $this->superEntityFor($this->superAjenoUser());
        $juego = $this->juego();

        // Modo scope: la raíz del alcance es el super_master ajeno.
        $this->actingAs($super, 'sanctum')
            ->postJson('/api/v1/limites/batch', [
                'scope' => ['tipo' => 'super_master', 'id' => $superAjeno->id],
                'limites' => [
                    [
                        'juego_id' => $juego->id,
                        'moneda' => 'bs',
                        'limite_maximo' => 1234,
                    ],
                ],
            ])
            ->assertStatus(403)
            ->assertJsonPath('message', 'No tienes acceso a la entidad raíz del alcance.');

        // Modo legacy: la entidad ajena viaja explícita en el ítem.
        $this->actingAs($super, 'sanctum')
            ->postJson('/api/v1/limites/batch', [
                'limites' => [
                    [
                        'juego_id' => $juego->id,
                        'entidad_tipo' => 'super_master',
                        'entidad_id' => $superAjeno->id,
                        'moneda' => 'bs',
                        'limite_maximo' => 1234,
                    ],
                ],
            ])
            ->assertStatus(403)
            ->assertJsonPath('message', 'No tienes acceso a esta entidad.');

        $this->assertDatabaseMissing('juego_limites', [
            'juego_id' => $juego->id,
            'entidad_tipo' => 'super_master',
            'entidad_id' => $superAjeno->id,
        ]);
        $this->assertDatabaseMissing('audit_events', ['action' => 'game.limits_batch_updated']);
    }

    public function test_super_master_de_otro_arbol_no_puede_eliminar_un_limite_de_super_master_ajeno(): void
    {
        $super = User::where('email', 'super@lotto.com')->firstOrFail();
        $superAjeno = $this->superEntityFor($this->superAjenoUser());

        $limite = JuegoLimite::create([
            'juego_id' => $this->juego()->id,
            'entidad_tipo' => 'super_master',
            'entidad_id' => $superAjeno->id,
            'moneda' => 'bs',
            'limite_maximo' => 500,
        ]);

        $this->actingAs($super, 'sanctum')
            ->deleteJson('/api/v1/limites/'.$limite->id, [
                'reason_code' => 'business_decision',
            ])
            ->assertStatus(403)
            ->assertJsonPath('message', 'No tienes acceso a esta entidad.');

        $this->assertDatabaseHas('juego_limites', [
            'id' => $limite->id,
            'entidad_tipo' => 'super_master',
            'entidad_id' => $superAjeno->id,
        ]);
        $this->assertDatabaseMissing('audit_events', ['action' => 'game.limit_deleted']);
    }

    public function test_super_master_crea_limites_para_su_propio_super_master(): void
    {
        $super = User::where('email', 'super@lotto.com')->firstOrFail();
        $propio = $super->operador->entidad;
        $juego = $this->juego();

        $this->actingAs($super, 'sanctum')
            ->putJson('/api/v1/limites/'.$juego->id, [
                'entidad_tipo' => 'super_master',
                'entidad_id' => $propio->id,
                'moneda' => 'bs',
                'limite_maximo' => 5000,
            ])
            ->assertSuccessful();

        $this->assertDatabaseHas('juego_limites', [
            'juego_id' => $juego->id,
            'entidad_tipo' => 'super_master',
            'entidad_id' => $propio->id,
            'moneda' => 'bs',
            'limite_maximo' => 5000,
        ]);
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
