<?php

namespace Tests\Feature;

use App\Models\Juego;
use App\Models\JuegoLimite;
use App\Models\Master;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\EscenariosDeAlcanceGlobal;
use Tests\TestCase;

/**
 * Alcance masivo de masters del panel de límites.
 *
 * El nivel `masters` es el primer hijo del super_master, así que la lectura
 * masiva (`GET /api/v1/limites?scope=masters`) y el guardado masivo
 * (`POST /api/v1/limites/batch` con `scope.tipo = masters`) siguen el mismo
 * recorte por rol que los demás niveles: el super_master ve los masters de su
 * árbol, el master solo el suyo, el principal de sistema los de todos los
 * árboles y los roles por debajo de master no tienen este alcance.
 */
final class LimitesScopeMastersTest extends TestCase
{
    use EscenariosDeAlcanceGlobal;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    // ==================================================
    // LECTURA MASIVA — GET /api/v1/limites?scope=masters
    // ==================================================

    public function test_scope_masters_super_master_ve_solo_los_masters_de_su_arbol(): void
    {
        $propio = $this->arbol('masters-propio');
        $ajeno = $this->arbol('masters-ajeno');
        $juego = $this->juego('lectura-super');

        JuegoLimite::create([
            'juego_id' => $juego->id,
            'entidad_tipo' => 'master',
            'entidad_id' => $propio['master']->id,
            'moneda' => 'bs',
            'limite_maximo' => 900,
        ]);

        $response = $this->actingAs($this->actor('super_master', $propio), 'sanctum')
            ->getJson('/api/v1/limites?scope=masters');

        $response->assertOk();

        $data = $response->json('data');
        $ids = collect($data['entidades'])->pluck('id')->all();

        $this->assertSame([$propio['master']->id], $ids, 'el super_master solo ve los masters de su árbol');
        $this->assertNotContains($ajeno['master']->id, $ids);
        $this->assertSame('master', $data['entidades'][0]['tipo']);

        $clave = $propio['master']->id.':'.$juego->id.':bs';
        $this->assertNotNull($data['limites'][$clave]);
        $this->assertEquals(900.0, $data['limites'][$clave]['limite_maximo']);
        $this->assertArrayNotHasKey('origen', $data);
    }

    public function test_scope_masters_master_ve_solo_su_propia_entidad(): void
    {
        $propio = $this->arbol('masters-master');
        $hermano = Master::factory()->create([
            'super_master_id' => $propio['super']->id,
            'name' => 'Master hermano',
            'code' => 'M-hermano',
        ]);

        $response = $this->actingAs($this->actor('master', $propio), 'sanctum')
            ->getJson('/api/v1/limites?scope=masters');

        $response->assertOk();

        $ids = collect($response->json('data.entidades'))->pluck('id')->all();

        $this->assertSame([$propio['master']->id], $ids, 'el master solo ve su propia entidad');
        $this->assertNotContains($hermano->id, $ids);
    }

    public function test_scope_masters_principal_de_sistema_ve_los_masters_de_todos_los_arboles(): void
    {
        $propio = $this->arbol('masters-sistema-1');
        $ajeno = $this->arbol('masters-sistema-2');

        $response = $this->actingAs($this->principalDeSistema(), 'sanctum')
            ->getJson('/api/v1/limites?scope=masters');

        $response->assertOk();

        $ids = collect($response->json('data.entidades'))->pluck('id')->all();

        $this->assertContains($propio['master']->id, $ids);
        $this->assertContains($ajeno['master']->id, $ids);
    }

    public function test_scope_masters_roles_por_debajo_de_master_no_tienen_alcance(): void
    {
        $arbol = $this->arbol('masters-inferiores');
        $this->juego('lectura-inferiores');

        foreach (['banca', 'grupo', 'agencia'] as $rol) {
            $response = $this->actingAs($this->actor($rol, $arbol), 'sanctum')
                ->getJson('/api/v1/limites?scope=masters');

            $response->assertOk();

            $data = $response->json('data');

            $this->assertSame([], $data['entidades'], "el rol {$rol} no tiene alcance de masters");
            $this->assertSame([], $data['limites'], "el rol {$rol} no ve límites de masters");
        }
    }

    public function test_scope_masters_no_admite_filtro_de_entidad_raiz(): void
    {
        $arbol = $this->arbol('masters-raiz');

        $this->actingAs($this->actor('super_master', $arbol), 'sanctum')
            ->getJson('/api/v1/limites?scope=masters&banca_id='.$arbol['banca']->id)
            ->assertStatus(422);
    }

    public function test_scope_invalido_sigue_devolviendo_422(): void
    {
        $arbol = $this->arbol('masters-invalido');

        $this->actingAs($this->actor('master', $arbol), 'sanctum')
            ->getJson('/api/v1/limites?scope=invalido')
            ->assertStatus(422)
            ->assertJsonValidationErrors('scope');
    }

    // ==================================================
    // GUARDADO MASIVO — POST /api/v1/limites/batch
    // ==================================================

    public function test_batch_scope_masters_super_master_escribe_en_los_masters_de_su_arbol(): void
    {
        $propio = $this->arbol('masters-escritura-super');
        $ajeno = $this->arbol('masters-escritura-ajeno');
        $juego = $this->juego('escritura-super');

        $this->actingAs($this->actor('super_master', $propio), 'sanctum')
            ->postJson('/api/v1/limites/batch', [
                'scope' => ['tipo' => 'masters'],
                'limites' => [
                    ['juego_id' => $juego->id, 'moneda' => 'bs', 'limite_maximo' => 900],
                ],
                'reason_code' => 'business_decision',
            ])
            ->assertCreated();

        $this->assertDatabaseHas('juego_limites', [
            'juego_id' => $juego->id,
            'entidad_tipo' => 'master',
            'entidad_id' => $propio['master']->id,
            'moneda' => 'bs',
            'limite_maximo' => 900,
        ]);
        $this->assertDatabaseMissing('juego_limites', [
            'juego_id' => $juego->id,
            'entidad_tipo' => 'master',
            'entidad_id' => $ajeno['master']->id,
        ]);
    }

    public function test_batch_scope_masters_master_escribe_solo_en_el_suyo(): void
    {
        $propio = $this->arbol('masters-escritura-master');
        $hermano = Master::factory()->create([
            'super_master_id' => $propio['super']->id,
            'name' => 'Master hermano',
            'code' => 'M-hermano-escritura',
        ]);
        $juego = $this->juego('escritura-master');

        $this->actingAs($this->actor('master', $propio), 'sanctum')
            ->postJson('/api/v1/limites/batch', [
                'scope' => ['tipo' => 'masters'],
                'limites' => [
                    ['juego_id' => $juego->id, 'moneda' => 'bs', 'limite_maximo' => 800],
                ],
                'reason_code' => 'business_decision',
            ])
            ->assertCreated();

        $this->assertDatabaseHas('juego_limites', [
            'juego_id' => $juego->id,
            'entidad_tipo' => 'master',
            'entidad_id' => $propio['master']->id,
            'moneda' => 'bs',
            'limite_maximo' => 800,
        ]);
        $this->assertDatabaseMissing('juego_limites', [
            'juego_id' => $juego->id,
            'entidad_tipo' => 'master',
            'entidad_id' => $hermano->id,
        ]);
    }

    public function test_batch_scope_masters_roles_por_debajo_de_master_reciben_403_sin_persistir(): void
    {
        $arbol = $this->arbol('masters-escritura-inferiores');
        $juego = $this->juego('escritura-inferiores');

        foreach (['banca', 'grupo', 'agencia'] as $rol) {
            $this->actingAs($this->actor($rol, $arbol), 'sanctum')
                ->postJson('/api/v1/limites/batch', [
                    'scope' => ['tipo' => 'masters'],
                    'limites' => [
                        ['juego_id' => $juego->id, 'moneda' => 'bs', 'limite_maximo' => 700],
                    ],
                    'reason_code' => 'business_decision',
                ])
                ->assertForbidden();
        }

        $this->assertDatabaseMissing('juego_limites', [
            'juego_id' => $juego->id,
            'entidad_tipo' => 'master',
        ]);
    }

    public function test_batch_scope_masters_no_admite_raiz_y_no_escribe(): void
    {
        $arbol = $this->arbol('masters-escritura-raiz');
        $juego = $this->juego('escritura-raiz');

        $this->actingAs($this->actor('super_master', $arbol), 'sanctum')
            ->postJson('/api/v1/limites/batch', [
                'scope' => ['tipo' => 'masters', 'id' => $arbol['master']->id],
                'limites' => [
                    ['juego_id' => $juego->id, 'moneda' => 'bs', 'limite_maximo' => 600],
                ],
                'reason_code' => 'business_decision',
            ])
            ->assertStatus(422);

        $this->assertDatabaseMissing('juego_limites', [
            'juego_id' => $juego->id,
            'entidad_tipo' => 'master',
        ]);
    }

    public function test_batch_scope_tipo_invalido_sigue_devolviendo_422(): void
    {
        $arbol = $this->arbol('masters-escritura-invalido');
        $juego = $this->juego('escritura-invalido');

        $this->actingAs($this->actor('super_master', $arbol), 'sanctum')
            ->postJson('/api/v1/limites/batch', [
                'scope' => ['tipo' => 'invalido'],
                'limites' => [
                    ['juego_id' => $juego->id, 'moneda' => 'bs', 'limite_maximo' => 600],
                ],
                'reason_code' => 'business_decision',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('scope.tipo');
    }

    /**
     * @param  array{super: mixed, master: mixed, banca: mixed, grupo: mixed, agencia: mixed, taquilla: mixed}  $arbol
     */
    private function actor(string $rol, array $arbol): User
    {
        $usuario = $this->usuarioDeNegocio($rol, $rol.'-masters@lotto.com');

        match ($rol) {
            'super_master' => $this->vincularOperador($usuario, 'super_master', $arbol['super']->id),
            'master' => $this->vincularOperador($usuario, 'master', $arbol['master']->id),
            'banca' => $this->vincularOperador($usuario, 'banca', $arbol['banca']->id),
            'grupo' => $this->vincularOperador($usuario, 'grupo', $arbol['grupo']->id),
            'agencia' => $this->vincularOperador($usuario, 'agencia', $arbol['agencia']->id),
        };

        return $usuario->fresh();
    }

    private function juego(string $sufijo): Juego
    {
        return Juego::create([
            'name' => 'Juego masters '.$sufijo,
            'slug' => 'juego-masters-'.$sufijo,
            'type' => 'animalitos',
            'active' => true,
        ]);
    }
}
