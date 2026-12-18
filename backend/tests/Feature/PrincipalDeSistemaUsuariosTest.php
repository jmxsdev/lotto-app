<?php

namespace Tests\Feature;

use App\Models\AuditEvent;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\EscenariosDeAlcanceGlobal;
use Tests\TestCase;

/**
 * Usuarios de negocio de cualquier árbol desde el principal de sistema.
 *
 * Lo que fija este pin: el principal de sistema lista, ve, crea, edita
 * (incluido desactivar y reactivar) y elimina usuarios de negocio de dos
 * árboles distintos, con `created_by` propio y con la evidencia de auditoría
 * que lo identifica; el alta de `master` y de `super_master` y la asignación
 * del rol de sistema siguen fuera de HTTP, y los roles de negocio conservan
 * su matriz de rangos y subárboles.
 */
final class PrincipalDeSistemaUsuariosTest extends TestCase
{
    use EscenariosDeAlcanceGlobal;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    public function test_el_listado_de_usuarios_muestra_los_dos_arboles(): void
    {
        $principal = $this->principalDeSistema();
        $arbolA = $this->arbol('usuarios-a');
        $arbolB = $this->arbol('usuarios-b');

        $deA = $this->usuarioDeNegocio('banca', 'banca-a@lotto.com', ['banca_id' => $arbolA['banca']->id]);
        $deB = $this->usuarioDeNegocio('banca', 'banca-b@lotto.com', ['banca_id' => $arbolB['banca']->id]);

        $response = $this->actingAs($principal, 'sanctum')->getJson('/api/v1/users');

        $response->assertOk();

        $ids = collect($response->json())->pluck('id')->all();

        $this->assertContains($deA->id, $ids);
        $this->assertContains($deB->id, $ids);
    }

    public function test_la_ficha_de_usuarios_de_dos_arboles_es_visible(): void
    {
        $principal = $this->principalDeSistema();
        $arbolA = $this->arbol('ficha-a');
        $arbolB = $this->arbol('ficha-b');

        $deA = $this->usuarioDeNegocio('banca', 'ficha-a@lotto.com', ['banca_id' => $arbolA['banca']->id]);
        $deB = $this->usuarioDeNegocio('agencia', 'ficha-b@lotto.com', [
            'agencia_id' => $arbolB['agencia']->id,
            'grupo_id' => $arbolB['grupo']->id,
            'banca_id' => $arbolB['banca']->id,
        ]);

        $this->actingAs($principal, 'sanctum')
            ->getJson('/api/v1/users/'.$deA->id)
            ->assertOk()
            ->assertJsonPath('id', $deA->id);

        $this->actingAs($principal, 'sanctum')
            ->getJson('/api/v1/users/'.$deB->id)
            ->assertOk()
            ->assertJsonPath('id', $deB->id);
    }

    public function test_crea_usuarios_de_negocio_con_vinculos_completos_en_dos_arboles(): void
    {
        $principal = $this->principalDeSistema();
        $arbolA = $this->arbol('alta-a');
        $arbolB = $this->arbol('alta-b');

        $this->actingAs($principal, 'sanctum')
            ->postJson('/api/v1/users', [
                'user_name' => 'Banca del árbol A',
                'user_email' => 'alta-banca-a@lotto.com',
                'user_password' => 'password-seguro',
                'role' => 'banca',
                'banca_id' => $arbolA['banca']->id,
            ])
            ->assertCreated();

        $this->actingAs($principal, 'sanctum')
            ->postJson('/api/v1/users', [
                'user_name' => 'Taquilla del árbol B',
                'user_email' => 'alta-taquilla-b@lotto.com',
                'user_password' => 'password-seguro',
                'role' => 'taquilla',
                'taquilla_id' => $arbolB['taquilla']->id,
            ])
            ->assertCreated();

        $bancaA = User::where('email', 'alta-banca-a@lotto.com')->firstOrFail();
        $taquillaB = User::where('email', 'alta-taquilla-b@lotto.com')->firstOrFail();

        $this->assertSame($principal->id, $bancaA->created_by);
        $this->assertDatabaseHas('operadores', [
            'user_id' => $bancaA->id,
            'entidad_tipo' => 'banca',
            'entidad_id' => $arbolA['banca']->id,
            'active' => true,
        ]);

        $this->assertSame($principal->id, $taquillaB->created_by);
        $this->assertDatabaseHas('operadores', [
            'user_id' => $taquillaB->id,
            'entidad_tipo' => 'taquilla',
            'entidad_id' => $arbolB['taquilla']->id,
            'active' => true,
        ]);

        $this->assertSame($arbolB['grupo']->id, $taquillaB->ambito()->grupoId());
        $this->assertSame($arbolB['banca']->id, $taquillaB->ambito()->bancaId());
    }

    public function test_edita_usuarios_de_negocio_de_dos_arboles_incluido_desactivar_y_reactivar(): void
    {
        $principal = $this->principalDeSistema();
        $arbolA = $this->arbol('edita-a');
        $arbolB = $this->arbol('edita-b');

        $deA = $this->usuarioDeNegocio('banca', 'edita-a@lotto.com', ['banca_id' => $arbolA['banca']->id]);
        $deB = $this->usuarioDeNegocio('grupo', 'edita-b@lotto.com', [
            'grupo_id' => $arbolB['grupo']->id,
            'banca_id' => $arbolB['banca']->id,
        ]);

        $this->actingAs($principal, 'sanctum')
            ->putJson('/api/v1/users/'.$deA->id, ['name' => 'Banca renombrada'])
            ->assertOk();

        $this->assertSame('Banca renombrada', $deA->fresh()->name);

        $this->actingAs($principal, 'sanctum')
            ->putJson('/api/v1/users/'.$deB->id, [
                'active' => false,
                'reason_code' => 'employee_offboarding',
            ])
            ->assertOk();

        $this->assertFalse($deB->fresh()->active);

        $this->actingAs($principal, 'sanctum')
            ->putJson('/api/v1/users/'.$deB->id, [
                'active' => true,
                'reason_code' => 'business_decision',
            ])
            ->assertOk();

        $this->assertTrue($deB->fresh()->active);
    }

    public function test_elimina_un_usuario_de_negocio_de_otro_arbol(): void
    {
        $principal = $this->principalDeSistema();
        $arbol = $this->arbol('borrado');
        $objetivo = $this->usuarioDeNegocio('banca', 'borrado@lotto.com', ['banca_id' => $arbol['banca']->id]);

        $this->actingAs($principal, 'sanctum')
            ->deleteJson('/api/v1/users/'.$objetivo->id, ['reason_code' => 'employee_offboarding'])
            ->assertOk();

        $this->assertDatabaseMissing('users', ['id' => $objetivo->id]);
    }

    public function test_no_puede_crear_un_usuario_master_ni_un_super_master(): void
    {
        $principal = $this->principalDeSistema();
        $this->arbol('altas-denegadas');

        $this->actingAs($principal, 'sanctum')
            ->postJson('/api/v1/users', [
                'user_name' => 'Master sin destino',
                'user_email' => 'alta-master@lotto.com',
                'user_password' => 'password-seguro',
                'role' => 'master',
            ])
            ->assertStatus(403);

        $this->actingAs($principal, 'sanctum')
            ->postJson('/api/v1/users', [
                'user_name' => 'Super de sistema',
                'user_email' => 'alta-super@lotto.com',
                'user_password' => 'password-seguro',
                'role' => 'super_master',
            ])
            ->assertStatus(403);

        $this->assertDatabaseMissing('users', ['email' => 'alta-master@lotto.com']);
        $this->assertDatabaseMissing('users', ['email' => 'alta-super@lotto.com']);
    }

    public function test_no_puede_asignar_el_rol_de_sistema_por_http(): void
    {
        $principal = $this->principalDeSistema();
        $arbol = $this->arbol('rol-de-sistema');
        $objetivo = $this->usuarioDeNegocio('banca', 'rol-de-sistema@lotto.com', [
            'banca_id' => $arbol['banca']->id,
        ]);

        $this->actingAs($principal, 'sanctum')
            ->postJson('/api/v1/users', [
                'user_name' => 'Intento de sistema',
                'user_email' => 'intento-sistema@lotto.com',
                'user_password' => 'password-seguro',
                'role' => 'system_admin',
            ])
            ->assertStatus(422);

        $this->actingAs($principal, 'sanctum')
            ->putJson('/api/v1/users/'.$objetivo->id, ['role' => 'system_admin'])
            ->assertStatus(422);

        $this->assertDatabaseMissing('users', ['email' => 'intento-sistema@lotto.com']);
        $this->assertSame(['banca'], $objetivo->fresh()->getRoleNames()->all());
    }

    public function test_las_mutaciones_de_usuarios_registran_al_actor_de_sistema_con_su_rol(): void
    {
        $principal = $this->principalDeSistema();
        $arbol = $this->arbol('auditoria-usuarios');

        $this->actingAs($principal, 'sanctum')
            ->postJson('/api/v1/users', [
                'user_name' => 'Banca auditada',
                'user_email' => 'auditada@lotto.com',
                'user_password' => 'password-seguro',
                'role' => 'banca',
                'banca_id' => $arbol['banca']->id,
            ])
            ->assertCreated();

        $creado = User::where('email', 'auditada@lotto.com')->firstOrFail();

        $this->actingAs($principal, 'sanctum')
            ->putJson('/api/v1/users/'.$creado->id, ['name' => 'Banca auditada y renombrada'])
            ->assertOk();

        $this->actingAs($principal, 'sanctum')
            ->deleteJson('/api/v1/users/'.$creado->id, ['reason_code' => 'employee_offboarding'])
            ->assertOk();

        foreach (['user.created', 'user.updated', 'user.deleted'] as $accion) {
            $evento = AuditEvent::query()
                ->where('action', $accion)
                ->where('entity_type', 'user')
                ->where('entity_id', $creado->id)
                ->first();

            $this->assertNotNull($evento, "La mutación debe dejar el evento {$accion}.");
            $this->assertSame('user', $evento->actor_type);
            $this->assertSame($principal->id, (int) $evento->actor_id);
            $this->assertContains('system_admin', $evento->actor_roles ?? []);
            $this->assertSame($arbol['banca']->id, (int) $evento->banca_id);
        }
    }

    public function test_un_usuario_sin_nodo_resoluble_queda_fuera_del_alcance_del_principal_de_sistema(): void
    {
        $principal = $this->principalDeSistema();
        $sinArbol = $this->usuarioDeNegocio('super_master', 'super-sin-operador@lotto.com');

        $this->actingAs($principal, 'sanctum')
            ->getJson('/api/v1/users/'.$sinArbol->id)
            ->assertStatus(403);
    }

    public function test_los_roles_de_negocio_conservan_su_matriz_de_rangos_y_subarboles(): void
    {
        $arbolA = $this->arbol('matriz-a');
        $arbolB = $this->arbol('matriz-b');

        $actor = $this->usuarioDeNegocio('banca', 'matriz-actor@lotto.com', [
            'banca_id' => $arbolA['banca']->id,
        ]);
        $ajeno = $this->usuarioDeNegocio('banca', 'matriz-ajeno@lotto.com', [
            'banca_id' => $arbolB['banca']->id,
        ]);
        $propio = $this->usuarioDeNegocio('grupo', 'matriz-propio@lotto.com', [
            'grupo_id' => $arbolA['grupo']->id,
            'banca_id' => $arbolA['banca']->id,
        ]);

        $this->actingAs($actor, 'sanctum')
            ->getJson('/api/v1/users/'.$ajeno->id)
            ->assertStatus(403);

        $this->actingAs($actor, 'sanctum')
            ->getJson('/api/v1/users/'.$propio->id)
            ->assertOk();

        // El rol de un usuario de negocio sigue siendo inmutable.
        $this->actingAs($actor, 'sanctum')
            ->putJson('/api/v1/users/'.$propio->id, ['role' => 'agencia'])
            ->assertStatus(422);

        $this->assertSame(['grupo'], $propio->fresh()->getRoleNames()->all());
    }
}
