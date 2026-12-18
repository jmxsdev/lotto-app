<?php

namespace Tests\Feature;

use App\Models\AuditEvent;
use App\Models\ClaveOperativa;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\EscenariosDeAlcanceGlobal;
use Tests\TestCase;

/**
 * Configuración heredada, perfil y clave operativa desde el principal de
 * sistema.
 *
 * Lo que fija este pin: el principal de sistema escribe la configuración
 * heredada y el perfil de una entidad de cualquier árbol —incluido un
 * super_master ajeno— con su evento de auditoría en la misma transacción, lee
 * la clave operativa ajena y la valida, pero no la escribe ni la resetea ni la
 * desactiva, y su autoservicio de clave de cierre sigue rechazado por no tener
 * entidad asociada. Un actor de negocio de otro árbol sigue recibiendo 403.
 */
final class PrincipalDeSistemaConfiguracionYClaveTest extends TestCase
{
    use EscenariosDeAlcanceGlobal;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    public function test_configura_un_super_master_ajeno_con_auditoria_del_actor_de_sistema(): void
    {
        $principal = $this->principalDeSistema();
        $arbol = $this->arbol('config-super');

        $this->actingAs($principal, 'sanctum')
            ->putJson('/api/v1/entidades/super_master/'.$arbol['super']->id.'/configuracion', [
                'valores' => ['vigencia_premios' => 20],
                'reason_code' => 'business_decision',
            ])
            ->assertOk()
            ->assertJsonPath('efectiva.vigencia_premios.valor', 20);

        $this->assertDatabaseHas('configuraciones_entidad', [
            'entidad_tipo' => 'super_master',
            'entidad_id' => $arbol['super']->id,
            'clave' => 'vigencia_premios',
        ]);

        $evento = AuditEvent::query()
            ->where('action', 'entity.config_updated')
            ->where('entity_type', 'super_master')
            ->where('entity_id', $arbol['super']->id)
            ->first();

        $this->assertNotNull($evento, 'La configuración debe dejar su evento de auditoría.');
        $this->assertSame('user', $evento->actor_type);
        $this->assertSame($principal->id, (int) $evento->actor_id);
        $this->assertContains('system_admin', $evento->actor_roles ?? []);
    }

    public function test_configura_banca_y_taquilla_de_otro_arbol(): void
    {
        $principal = $this->principalDeSistema();
        $arbol = $this->arbol('config-ramas');

        foreach (['banca' => $arbol['banca'], 'taquilla' => $arbol['taquilla']] as $tipo => $entidad) {
            $this->actingAs($principal, 'sanctum')
                ->putJson("/api/v1/entidades/{$tipo}/".$entidad->id.'/configuracion', [
                    'valores' => ['vigencia_premios' => 15],
                    'reason_code' => 'business_decision',
                ])
                ->assertOk();

            $this->assertDatabaseHas('configuraciones_entidad', [
                'entidad_tipo' => $tipo,
                'entidad_id' => $entidad->id,
                'clave' => 'vigencia_premios',
            ]);
        }

        $evento = AuditEvent::query()
            ->where('action', 'entity.config_updated')
            ->where('entity_type', 'banca')
            ->where('entity_id', $arbol['banca']->id)
            ->first();

        $this->assertNotNull($evento);
        $this->assertSame($principal->id, (int) $evento->actor_id);
        $this->assertSame($arbol['banca']->id, (int) $evento->banca_id);
    }

    public function test_lee_y_actualiza_el_perfil_de_una_entidad_ajena(): void
    {
        $principal = $this->principalDeSistema();
        $arbol = $this->arbol('perfil');

        $this->actingAs($principal, 'sanctum')
            ->getJson('/api/v1/entidades/banca/'.$arbol['banca']->id.'/perfil')
            ->assertOk();

        $this->actingAs($principal, 'sanctum')
            ->putJson('/api/v1/entidades/banca/'.$arbol['banca']->id.'/perfil', [
                'contacto' => [
                    'email' => 'contacto-banca@lotto.com',
                    'telefono' => '04120000000',
                ],
                'reason_code' => 'business_decision',
            ])
            ->assertOk()
            ->assertJsonPath('perfil.contacto.email', 'contacto-banca@lotto.com');

        $this->assertDatabaseHas('audit_events', [
            'action' => 'entity.profile_updated',
            'entity_type' => 'banca',
            'entity_id' => $arbol['banca']->id,
            'actor_id' => $principal->id,
        ]);
    }

    public function test_lee_la_configuracion_de_una_entidad_ajena(): void
    {
        $principal = $this->principalDeSistema();
        $arbol = $this->arbol('lectura-config');

        $this->actingAs($principal, 'sanctum')
            ->getJson('/api/v1/entidades/banca/'.$arbol['banca']->id.'/configuracion')
            ->assertOk()
            ->assertJsonPath('entidad.tipo', 'banca');
    }

    public function test_un_actor_de_negocio_de_otro_arbol_sigue_rechazado(): void
    {
        $arbolA = $this->arbol('config-ajeno-a');
        $arbolB = $this->arbol('config-ajeno-b');

        $banca = $this->usuarioDeNegocio('banca', 'banca-config-ajena@lotto.com', [
            'banca_id' => $arbolA['banca']->id,
        ]);

        $this->actingAs($banca, 'sanctum')
            ->getJson('/api/v1/entidades/banca/'.$arbolB['banca']->id.'/configuracion')
            ->assertStatus(403);

        $this->actingAs($banca, 'sanctum')
            ->putJson('/api/v1/entidades/banca/'.$arbolB['banca']->id.'/configuracion', [
                'valores' => ['vigencia_premios' => 15],
                'reason_code' => 'business_decision',
            ])
            ->assertStatus(403);

        $this->assertDatabaseMissing('configuraciones_entidad', [
            'entidad_tipo' => 'banca',
            'entidad_id' => $arbolB['banca']->id,
        ]);
    }

    public function test_lee_y_valida_la_clave_operativa_ajena_pero_no_la_escribe(): void
    {
        $principal = $this->principalDeSistema();
        $arbol = $this->arbol('clave-ajena');

        $this->configurarClaveEntidad('banca', $arbol['banca']->id, '1234');

        $hashOriginal = ClaveOperativa::query()
            ->where('entidad_tipo', 'banca')
            ->where('entidad_id', $arbol['banca']->id)
            ->value('hash');

        $this->actingAs($principal, 'sanctum')
            ->getJson('/api/v1/entidades/banca/'.$arbol['banca']->id.'/clave-operativa')
            ->assertOk()
            ->assertJsonPath('configurada', true);

        $this->actingAs($principal, 'sanctum')
            ->postJson('/api/v1/entidades/banca/'.$arbol['banca']->id.'/clave-operativa/validar', [
                'clave' => '1234',
            ])
            ->assertOk()
            ->assertJsonPath('valida', true);

        $this->actingAs($principal, 'sanctum')
            ->putJson('/api/v1/entidades/banca/'.$arbol['banca']->id.'/clave-operativa', [
                'clave_nueva' => '9999',
                'reason_code' => 'business_decision',
            ])
            ->assertStatus(403);

        $this->actingAs($principal, 'sanctum')
            ->postJson('/api/v1/entidades/banca/'.$arbol['banca']->id.'/clave-operativa/reset', [
                'reason_code' => 'business_decision',
            ])
            ->assertStatus(403);

        $this->actingAs($principal, 'sanctum')
            ->patchJson('/api/v1/entidades/banca/'.$arbol['banca']->id.'/clave-operativa/desactivar', [
                'reason_code' => 'business_decision',
            ])
            ->assertStatus(403);

        $this->assertSame(
            $hashOriginal,
            ClaveOperativa::query()
                ->where('entidad_tipo', 'banca')
                ->where('entidad_id', $arbol['banca']->id)
                ->value('hash'),
            'La clave operativa ajena debe quedar intacta.'
        );
    }

    public function test_el_autoservicio_de_clave_de_cierre_sigue_rechazando_al_principal_de_sistema(): void
    {
        $principal = $this->principalDeSistema();

        $this->actingAs($principal, 'sanctum')
            ->getJson('/api/v1/usuarios/clave-cierre')
            ->assertStatus(422)
            ->assertJsonPath('message', 'El usuario no tiene una entidad asociada.');

        $this->actingAs($principal, 'sanctum')
            ->putJson('/api/v1/usuarios/clave-cierre', [
                'clave_nueva' => '1234',
                'reason_code' => 'business_decision',
            ])
            ->assertStatus(422)
            ->assertJsonPath('message', 'El usuario no tiene una entidad asociada.');
    }
}
