<?php

namespace Tests\Feature;

use App\Models\AuditEvent;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\Concerns\EscenariosDeAlcanceGlobal;
use Tests\TestCase;

/**
 * Protecciones del principal de sistema como usuario destino.
 *
 * Lo que fija este pin: por HTTP nadie borra, desactiva, degrada ni edita las
 * credenciales de un principal de sistema ajeno, y cada rechazo deja al
 * usuario y a su set de roles intactos y sin eventos de auditoría. El propio
 * principal conserva la autoedición no destructiva de su nombre, correo y
 * password.
 */
final class ProteccionDelPrincipalDeSistemaTest extends TestCase
{
    use EscenariosDeAlcanceGlobal;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    public function test_nadie_borra_a_un_principal_de_sistema_por_http(): void
    {
        $objetivo = $this->principalDeSistema();
        $arbol = $this->arbol('borrado-sistema');
        $negocio = $this->usuarioDeNegocio('banca', 'negocio-borrador@lotto.com', [
            'banca_id' => $arbol['banca']->id,
        ]);
        $otroPrincipal = $this->principalDeSistema('otro-principal-borrador@lotto.com');

        foreach ([$negocio, $otroPrincipal, $objetivo] as $actor) {
            $this->actingAs($actor, 'sanctum')
                ->deleteJson('/api/v1/users/'.$objetivo->id, ['reason_code' => 'employee_offboarding'])
                ->assertStatus(403);
        }

        $this->assertDatabaseHas('users', ['id' => $objetivo->id, 'email' => $objetivo->email]);
        $this->assertSame(['system_admin'], $objetivo->fresh()->getRoleNames()->all());
        $this->assertSame(0, $this->eventosDelUsuario($objetivo));
    }

    public function test_nadie_desactiva_a_un_principal_de_sistema_por_http(): void
    {
        $objetivo = $this->principalDeSistema();
        $arbol = $this->arbol('desactivacion-sistema');
        $negocio = $this->usuarioDeNegocio('banca', 'negocio-desactivador@lotto.com', [
            'banca_id' => $arbol['banca']->id,
        ]);
        $otroPrincipal = $this->principalDeSistema('otro-principal-desactivador@lotto.com');

        foreach ([$negocio, $otroPrincipal, $objetivo] as $actor) {
            $this->actingAs($actor, 'sanctum')
                ->putJson('/api/v1/users/'.$objetivo->id, [
                    'active' => false,
                    'reason_code' => 'employee_offboarding',
                ])
                ->assertStatus(403)
                ->assertExactJson(['message' => 'No autorizado.']);
        }

        $this->assertTrue($objetivo->fresh()->active);
        $this->assertSame(0, $this->eventosDelUsuario($objetivo));
    }

    public function test_la_solicitud_mixta_con_desactivacion_se_rechaza_entera_sin_persistir_el_nombre(): void
    {
        $objetivo = $this->principalDeSistema();
        $nombreOriginal = $objetivo->name;

        $this->actingAs($objetivo, 'sanctum')
            ->putJson('/api/v1/users/'.$objetivo->id, [
                'active' => false,
                'name' => 'Nombre que no debe persistir',
                'reason_code' => 'employee_offboarding',
            ])
            ->assertStatus(403)
            ->assertExactJson(['message' => 'No autorizado.']);

        $persistido = $objetivo->fresh();

        $this->assertSame($nombreOriginal, $persistido->name);
        $this->assertTrue($persistido->active);
        $this->assertSame(0, $this->eventosDelUsuario($objetivo));
    }

    public function test_no_se_puede_degradar_el_rol_de_un_principal_de_sistema(): void
    {
        $objetivo = $this->principalDeSistema();
        $arbol = $this->arbol('degradacion-sistema');
        $negocio = $this->usuarioDeNegocio('banca', 'negocio-degradador@lotto.com', [
            'banca_id' => $arbol['banca']->id,
        ]);
        $otroPrincipal = $this->principalDeSistema('otro-principal-degradador@lotto.com');

        foreach ([$negocio, $otroPrincipal, $objetivo] as $actor) {
            $this->actingAs($actor, 'sanctum')
                ->putJson('/api/v1/users/'.$objetivo->id, ['role' => 'banca'])
                ->assertStatus(422);
        }

        $this->assertSame(['system_admin'], $objetivo->fresh()->getRoleNames()->all());
        $this->assertSame(0, $this->eventosDelUsuario($objetivo));
    }

    public function test_otro_actor_no_puede_editar_las_credenciales_de_un_principal_de_sistema(): void
    {
        $objetivo = $this->principalDeSistema();
        $hashOriginal = $objetivo->password;
        $correoOriginal = $objetivo->email;
        $nombreOriginal = $objetivo->name;

        $arbol = $this->arbol('credenciales-sistema');
        $negocio = $this->usuarioDeNegocio('banca', 'negocio-credenciales@lotto.com', [
            'banca_id' => $arbol['banca']->id,
        ]);
        $otroPrincipal = $this->principalDeSistema('otro-principal-credenciales@lotto.com');

        foreach ([$negocio, $otroPrincipal] as $actor) {
            $this->actingAs($actor, 'sanctum')
                ->putJson('/api/v1/users/'.$objetivo->id, [
                    'name' => 'Nombre intrusionado',
                    'email' => 'intrusado@lotto.com',
                    'password' => 'password-intrusado',
                ])
                ->assertStatus(403)
                ->assertExactJson(['message' => 'No autorizado.']);
        }

        $persistido = $objetivo->fresh();

        $this->assertSame($hashOriginal, $persistido->password);
        $this->assertSame($correoOriginal, $persistido->email);
        $this->assertSame($nombreOriginal, $persistido->name);
        $this->assertSame(0, $this->eventosDelUsuario($objetivo));
    }

    public function test_un_actor_de_negocio_no_ve_a_un_principal_de_sistema_y_otro_principal_si(): void
    {
        $objetivo = $this->principalDeSistema();
        $arbol = $this->arbol('ficha-sistema');
        $negocio = $this->usuarioDeNegocio('banca', 'negocio-ficha@lotto.com', [
            'banca_id' => $arbol['banca']->id,
        ]);
        $otroPrincipal = $this->principalDeSistema('otro-principal-ficha@lotto.com');

        $this->actingAs($negocio, 'sanctum')
            ->getJson('/api/v1/users/'.$objetivo->id)
            ->assertStatus(403);

        $this->actingAs($otroPrincipal, 'sanctum')
            ->getJson('/api/v1/users/'.$objetivo->id)
            ->assertOk()
            ->assertJsonPath('id', $objetivo->id);
    }

    public function test_el_propio_principal_puede_editar_su_nombre_correo_y_password(): void
    {
        $principal = $this->principalDeSistema();

        $this->actingAs($principal, 'sanctum')
            ->putJson('/api/v1/users/'.$principal->id, [
                'name' => 'Principal renombrado',
                'email' => 'principal-renombrado@lotto.com',
                'password' => 'nueva-password-segura',
                'reason_code' => 'business_decision',
            ])
            ->assertOk();

        $persistido = $principal->fresh();

        $this->assertSame('Principal renombrado', $persistido->name);
        $this->assertSame('principal-renombrado@lotto.com', $persistido->email);
        $this->assertTrue(Hash::check('nueva-password-segura', $persistido->password));
        $this->assertDatabaseHas('audit_events', [
            'action' => 'user.password_reset_by_admin',
            'entity_type' => 'user',
            'entity_id' => $principal->id,
        ]);
    }

    public function test_el_propio_principal_puede_editarse_enviando_su_mismo_rol(): void
    {
        $principal = $this->principalDeSistema();

        $this->actingAs($principal, 'sanctum')
            ->putJson('/api/v1/users/'.$principal->id, [
                'name' => 'Principal con su mismo rol',
                'email' => 'principal-mismo-rol@lotto.com',
                'password' => 'nueva-password-segura',
                'role' => 'system_admin',
                'reason_code' => 'business_decision',
            ])
            ->assertOk();

        $persistido = $principal->fresh();

        $this->assertSame('Principal con su mismo rol', $persistido->name);
        $this->assertSame('principal-mismo-rol@lotto.com', $persistido->email);
        $this->assertTrue(Hash::check('nueva-password-segura', $persistido->password));
        $this->assertSame(['system_admin'], $persistido->getRoleNames()->all());
        $this->assertDatabaseHas('audit_events', [
            'action' => 'user.password_reset_by_admin',
            'entity_type' => 'user',
            'entity_id' => $principal->id,
        ]);
    }

    private function eventosDelUsuario(User $usuario): int
    {
        return AuditEvent::query()
            ->where('entity_type', 'user')
            ->where('entity_id', $usuario->id)
            ->count();
    }
}
