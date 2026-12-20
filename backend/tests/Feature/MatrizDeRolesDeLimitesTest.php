<?php

namespace Tests\Feature;

use App\Models\Juego;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\EscenariosDeAlcanceGlobal;
use Tests\TestCase;

/**
 * Matriz de roles de límites contrastada contra el comportamiento real de la
 * API.
 *
 * El panel habilita sus controles a partir de `panel/src/utils/matriz-roles-limites.json`.
 * Esta prueba recorre esa misma matriz y comprueba, por HTTP y contra la base
 * real, que cada rol ve o no la configuración de límites y que solo escribe
 * sobre los tipos de entidad que la matriz declara, incluido el principal de
 * sistema. Si el backend cambia de política, esta prueba falla; si el panel se
 * desvía del contrato, falla la prueba del panel.
 */
final class MatrizDeRolesDeLimitesTest extends TestCase
{
    use EscenariosDeAlcanceGlobal;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    public function test_la_api_respeta_la_matriz_de_roles_de_limites(): void
    {
        $contrato = $this->matriz();
        $arbol = $this->arbol('matriz-propia');
        $arbolAjeno = $this->arbol('matriz-ajena');

        foreach ($contrato['roles'] as $rol => $esperado) {
            $actor = $this->actorPara($rol, $arbol);
            $entidades = $rol === 'system_admin' ? $arbolAjeno : $arbol;

            $this->actingAs($actor, 'sanctum')
                ->getJson('/api/v1/limites?entidad_tipo=banca&entidad_id='.$entidades['banca']->id)
                ->assertStatus(
                    $esperado['ver'] ? 200 : 403,
                    "el rol {$rol} debe ".($esperado['ver'] ? 'ver' : 'no ver').' los límites',
                );

            foreach ($contrato['tipos_de_entidad'] as $tipo) {
                $this->actingAs($actor, 'sanctum')
                    ->postJson('/api/v1/limites/batch', [
                        'limites' => [[
                            'juego_id' => $this->juego($rol.'-'.$tipo)->id,
                            'entidad_tipo' => $tipo,
                            'entidad_id' => $entidades[$tipo]->id,
                            'moneda' => 'bs',
                            'limite_maximo' => 100,
                        ]],
                        'reason_code' => 'business_decision',
                    ])
                    ->assertStatus(
                        $esperado['escribe'][$tipo] ? 201 : 403,
                        "el rol {$rol} ".($esperado['escribe'][$tipo] ? 'debe' : 'no debe')." escribir sobre {$tipo}",
                    );
            }
        }
    }

    public function test_el_principal_de_sistema_escribe_limites_por_http_en_los_cuatro_tipos(): void
    {
        $principal = $this->principalDeSistema();
        $arbol = $this->arbol('matriz-sistema');
        $juego = $this->juego('sistema');

        foreach (['banca', 'grupo', 'agencia', 'taquilla'] as $tipo) {
            $this->actingAs($principal, 'sanctum')
                ->postJson('/api/v1/limites/batch', [
                    'limites' => [[
                        'juego_id' => $juego->id,
                        'entidad_tipo' => $tipo,
                        'entidad_id' => $arbol[$tipo]->id,
                        'moneda' => 'usd',
                        'limite_maximo' => 75,
                    ]],
                    'reason_code' => 'business_decision',
                ])
                ->assertCreated();

            $this->assertDatabaseHas('juego_limites', [
                'juego_id' => $juego->id,
                'entidad_tipo' => $tipo,
                'entidad_id' => $arbol[$tipo]->id,
                'moneda' => 'usd',
                'limite_maximo' => 75,
            ]);
        }
    }

    /**
     * @return array{tipos_de_entidad: array<int, string>, roles: array<string, array{ver: bool, escribe: array<string, bool>}>}
     */
    private function matriz(): array
    {
        $ruta = base_path('../panel/src/utils/matriz-roles-limites.json');

        $this->assertFileExists($ruta, 'el contrato de roles de límites debe existir para contrastarlo');

        return json_decode(file_get_contents($ruta), true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * @param  array{super: mixed, master: mixed, banca: mixed, grupo: mixed, agencia: mixed, taquilla: mixed}  $arbol
     */
    private function actorPara(string $rol, array $arbol): User
    {
        if ($rol === 'system_admin') {
            return $this->principalDeSistema();
        }

        $usuario = $this->usuarioDeNegocio($rol, $rol.'-matriz@lotto.com');

        match ($rol) {
            'super_master' => $this->vincularOperador($usuario, 'super_master', $arbol['super']->id),
            'master' => $this->vincularOperador($usuario, 'master', $arbol['master']->id),
            'banca' => $this->vincularOperador($usuario, 'banca', $arbol['banca']->id),
            'grupo' => $this->vincularOperador($usuario, 'grupo', $arbol['grupo']->id),
            'agencia' => $this->vincularOperador($usuario, 'agencia', $arbol['agencia']->id),
            'taquilla' => $this->vincularOperador($usuario, 'taquilla', $arbol['taquilla']->id),
        };

        return $usuario->fresh();
    }

    private function juego(string $sufijo): Juego
    {
        return Juego::create([
            'name' => 'Juego matriz '.$sufijo,
            'slug' => 'juego-matriz-'.$sufijo,
            'type' => 'animalitos',
            'active' => true,
        ]);
    }
}
