<?php

namespace Tests\Feature;

use App\Models\Juego;
use App\Models\JuegoLimite;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\EscenariosDeAlcanceGlobal;
use Tests\TestCase;

/**
 * Lectura masiva de agencias: `GET /api/v1/limites?scope=agencias`.
 *
 * El alcance por tipo existía para escritura masiva pero la lectura solo
 * aceptaba bancas, grupos y taquillas. Estas pruebas fijan que la matriz de
 * agencias visibles para el rol se devuelve igual que la de los otros niveles:
 * indexada por "agencia_id:juego_id:moneda", con `mixto` por juego×moneda y
 * recortada al alcance del actor.
 */
final class LecturaMasivaDeAgenciasTest extends TestCase
{
    use EscenariosDeAlcanceGlobal;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    public function test_scope_agencias_devuelve_la_matriz_de_las_agencias_visibles(): void
    {
        $principal = $this->principalDeSistema();
        $arbolA = $this->arbol('lectura-agencias-a');
        $arbolB = $this->arbol('lectura-agencias-b');
        $juego = $this->juego();

        JuegoLimite::create([
            'juego_id' => $juego->id,
            'entidad_tipo' => 'agencia',
            'entidad_id' => $arbolA['agencia']->id,
            'moneda' => 'bs',
            'limite_maximo' => 250,
        ]);

        $respuesta = $this->actingAs($principal, 'sanctum')
            ->getJson('/api/v1/limites?scope=agencias')
            ->assertOk();

        $data = $respuesta->json('data');
        $ids = array_map(static fn (array $entidad): int => (int) $entidad['id'], $data['entidades']);

        $this->assertContains($arbolA['agencia']->id, $ids);
        $this->assertContains($arbolB['agencia']->id, $ids);
        $this->assertSame('agencia', $data['entidades'][0]['tipo']);

        $claveConFila = $arbolA['agencia']->id.':'.$juego->id.':bs';
        $claveSinFila = $arbolB['agencia']->id.':'.$juego->id.':bs';

        $this->assertEquals(250.0, $data['limites'][$claveConFila]['limite_maximo']);
        $this->assertNull($data['limites'][$claveSinFila]);
        $this->assertTrue($data['mixto'][$juego->id.':bs']);
    }

    public function test_scope_agencias_de_una_agencia_solo_incluye_su_propia_agencia(): void
    {
        $arbolPropio = $this->arbol('lectura-agencias-propia');
        $arbolAjeno = $this->arbol('lectura-agencias-ajena');
        $juego = $this->juego();

        $agencia = $this->usuarioDeNegocio('agencia', 'agencia-lectura@lotto.com', [
            'agencia_id' => $arbolPropio['agencia']->id,
        ]);

        $data = $this->actingAs($agencia, 'sanctum')
            ->getJson('/api/v1/limites?scope=agencias')
            ->assertOk()
            ->json('data');

        $ids = array_map(static fn (array $entidad): int => (int) $entidad['id'], $data['entidades']);

        $this->assertSame([$arbolPropio['agencia']->id], $ids);
        $this->assertArrayNotHasKey($arbolAjeno['agencia']->id.':'.$juego->id.':bs', $data['limites']);
    }

    public function test_scope_invalido_sigue_respondiendo_422(): void
    {
        $principal = $this->principalDeSistema();

        $this->actingAs($principal, 'sanctum')
            ->getJson('/api/v1/limites?scope=invalido')
            ->assertStatus(422)
            ->assertJsonValidationErrors('scope');
    }

    private function juego(): Juego
    {
        return Juego::create([
            'name' => 'Juego de lectura masiva de agencias',
            'slug' => 'juego-lectura-masiva-agencias',
            'type' => 'animalitos',
            'active' => true,
        ]);
    }
}
