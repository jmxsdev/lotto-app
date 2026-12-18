<?php

namespace Tests\Feature;

use App\Models\Juego;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\EscenariosDeAlcanceGlobal;
use Tests\TestCase;

/**
 * Login de panel y gate grueso del principal de sistema.
 *
 * Lo que fija este pin: el principal de sistema entra al panel existente con
 * su token y sin filas de permiso (su acceso se resuelve por bypass de rol,
 * igual que `super_master`), atraviesa el middleware `permission:*` de las
 * rutas del panel, y ninguna de esas dos cosas cambia para los roles de
 * negocio ni para la taquilla.
 */
final class PrincipalDeSistemaLoginYGateTest extends TestCase
{
    use EscenariosDeAlcanceGlobal;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    public function test_el_principal_de_sistema_entra_al_panel_con_token_y_sin_filas_de_permiso(): void
    {
        $principal = $this->principalDeSistema();

        $response = $this->postJson('/api/v1/login', [
            'email' => $principal->email,
            'password' => 'password',
        ], ['X-Panel' => 'true']);

        $response->assertOk()
            ->assertJsonPath('role', 'system_admin')
            ->assertJsonPath('user.permissions', []);

        $this->assertNotEmpty($response->json('token'), 'El login de panel debe emitir un token.');
    }

    public function test_el_principal_de_sistema_sin_encabezado_de_panel_sigue_rechazado(): void
    {
        $principal = $this->principalDeSistema();

        $this->postJson('/api/v1/login', [
            'email' => $principal->email,
            'password' => 'password',
        ])
            ->assertStatus(403)
            ->assertJsonPath('message', 'Use el panel de administración para acceder.');
    }

    public function test_la_taquilla_sigue_sin_poder_entrar_al_panel(): void
    {
        $arbol = $this->arbol('taquilla-panel');
        $taquilla = $this->usuarioDeNegocio('taquilla', 'taquilla-panel@lotto.com', [
            'taquilla_id' => $arbol['taquilla']->id,
            'grupo_id' => $arbol['grupo']->id,
            'banca_id' => $arbol['banca']->id,
            'agencia_id' => $arbol['agencia']->id,
        ]);

        $this->postJson('/api/v1/login', [
            'email' => $taquilla->email,
            'password' => 'password',
        ], [
            'X-Panel' => 'true',
            'X-Device-Fingerprint' => 'huella-taquilla-panel',
        ])
            ->assertStatus(403)
            ->assertJsonPath('message', 'Las taquillas deben usar la app de escritorio.');
    }

    public function test_un_rol_de_negocio_sigue_entrando_al_panel_con_sus_permisos(): void
    {
        $banca = $this->usuarioDeNegocio('banca', 'banca-panel@lotto.com', [
            'banca_id' => $this->arbol('banca-panel')['banca']->id,
        ]);

        $response = $this->postJson('/api/v1/login', [
            'email' => $banca->email,
            'password' => 'password',
        ], ['X-Panel' => 'true']);

        $response->assertOk()
            ->assertJsonPath('role', 'banca');

        $this->assertContains('view_users', $response->json('user.permissions'));
    }

    public function test_el_payload_de_permisos_de_la_sesion_es_vacio_para_el_principal_de_sistema(): void
    {
        $principal = $this->principalDeSistema();

        $this->actingAs($principal, 'sanctum')
            ->getJson('/api/v1/user')
            ->assertOk()
            ->assertJsonPath('permissions', []);
    }

    public function test_el_principal_de_sistema_atraviesa_el_gate_grueso_de_las_rutas_con_permiso(): void
    {
        $principal = $this->principalDeSistema();
        $arbol = $this->arbol('gate');
        $juego = Juego::create([
            'name' => 'Juego de alcance global',
            'slug' => 'juego-alcance-global',
            'type' => 'animalitos',
            'active' => true,
        ]);

        $rutas = [
            '/api/v1/users',
            '/api/v1/bancas',
            '/api/v1/grupos',
            '/api/v1/agencias',
            '/api/v1/taquillas',
            '/api/v1/masters',
            '/api/v1/entidades/super_master/'.$arbol['super']->id.'/configuracion',
            '/api/v1/entidades/banca/'.$arbol['banca']->id.'/perfil',
            '/api/v1/entidades/banca/'.$arbol['banca']->id.'/clave-operativa',
            '/api/v1/limites/'.$juego->id,
            '/api/v1/audit-events',
            '/api/v1/logs',
            '/api/v1/configuraciones/apuestas-vencimiento',
        ];

        foreach ($rutas as $ruta) {
            $this->actingAs($principal, 'sanctum')
                ->getJson($ruta)
                ->assertOk();
        }
    }

    public function test_un_rol_de_negocio_sin_el_permiso_sigue_rechazado_por_el_middleware(): void
    {
        $arbol = $this->arbol('sin-permiso');
        $grupo = $this->usuarioDeNegocio('grupo', 'grupo-sin-permiso@lotto.com', [
            'grupo_id' => $arbol['grupo']->id,
            'banca_id' => $arbol['banca']->id,
        ]);

        $this->actingAs($grupo, 'sanctum')
            ->getJson('/api/v1/bancas')
            ->assertStatus(403);
    }
}
