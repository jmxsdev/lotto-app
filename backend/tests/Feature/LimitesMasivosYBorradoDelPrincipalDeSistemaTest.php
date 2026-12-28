<?php

namespace Tests\Feature;

use App\Models\AuditEvent;
use App\Models\Banca;
use App\Models\Juego;
use App\Models\JuegoLimite;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\EscenariosDeAlcanceGlobal;
use Tests\TestCase;

/**
 * Límites masivos y borrado de límites desde el principal de sistema.
 *
 * Lo que fija este pin: el principal de sistema aplica el batch de límites
 * —tanto con entidad explícita como con expansión por scope— y elimina
 * límites de dos árboles distintos, y cada una de esas escrituras deja su fila
 * de auditoría persistida con la identidad del actor de sistema. La banca
 * conserva su escritura de límites dentro de su propio árbol.
 */
final class LimitesMasivosYBorradoDelPrincipalDeSistemaTest extends TestCase
{
    use EscenariosDeAlcanceGlobal;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    public function test_el_principal_de_sistema_aplica_limites_masivos_en_dos_arboles_con_auditoria_persistida(): void
    {
        $principal = $this->principalDeSistema();
        $arbolA = $this->arbol('batch-a');
        $arbolB = $this->arbol('batch-b');
        $juego = $this->juego();

        $this->actingAs($principal, 'sanctum')
            ->postJson('/api/v1/limites/batch', [
                'limites' => [
                    ['juego_id' => $juego->id, 'entidad_tipo' => 'banca', 'entidad_id' => $arbolA['banca']->id, 'moneda' => 'bs', 'limite_maximo' => 500],
                    ['juego_id' => $juego->id, 'entidad_tipo' => 'banca', 'entidad_id' => $arbolB['banca']->id, 'moneda' => 'bs', 'limite_maximo' => 700],
                ],
                'reason_code' => 'business_decision',
            ])
            ->assertCreated();

        $this->assertDatabaseHas('juego_limites', [
            'juego_id' => $juego->id,
            'entidad_tipo' => 'banca',
            'entidad_id' => $arbolA['banca']->id,
            'moneda' => 'bs',
            'limite_maximo' => 500,
        ]);
        $this->assertDatabaseHas('juego_limites', [
            'juego_id' => $juego->id,
            'entidad_tipo' => 'banca',
            'entidad_id' => $arbolB['banca']->id,
            'moneda' => 'bs',
            'limite_maximo' => 700,
        ]);

        $evento = $this->eventoDe('game.limits_batch_updated');

        $this->assertSame('juego_limite', $evento->entity_type);
        $this->assertNull($evento->entity_id);
        $this->assertSame(2, $evento->context['count']);
        $this->assertSame('business_decision', $evento->reason_code);
        $this->assertSame($principal->id, (int) $evento->actor_id);
        $this->assertSame('user', $evento->actor_type);
        $this->assertContains('system_admin', $evento->actor_roles ?? []);
    }

    public function test_el_principal_de_sistema_expande_el_scope_masivo_a_los_dos_arboles(): void
    {
        $principal = $this->principalDeSistema();
        $arbolA = $this->arbol('scope-a');
        $arbolB = $this->arbol('scope-b');
        $juego = $this->juego();

        $this->actingAs($principal, 'sanctum')
            ->postJson('/api/v1/limites/batch', [
                'scope' => ['tipo' => 'bancas'],
                'limites' => [
                    ['juego_id' => $juego->id, 'moneda' => 'usd', 'limite_maximo' => 50],
                ],
                'reason_code' => 'business_decision',
            ])
            ->assertCreated();

        foreach ([$arbolA['banca'], $arbolB['banca']] as $banca) {
            $this->assertDatabaseHas('juego_limites', [
                'juego_id' => $juego->id,
                'entidad_tipo' => 'banca',
                'entidad_id' => $banca->id,
                'moneda' => 'usd',
                'limite_maximo' => 50,
            ]);
        }

        $evento = $this->eventoDe('game.limits_batch_updated');

        $this->assertSame(2, $evento->context['count']);
        $this->assertSame('bancas', $evento->context['scope']['tipo']);
        $this->assertSame($principal->id, (int) $evento->actor_id);
        $this->assertContains('system_admin', $evento->actor_roles ?? []);
    }

    public function test_el_principal_de_sistema_elimina_limites_de_dos_arboles_con_auditoria_persistida(): void
    {
        $principal = $this->principalDeSistema();
        $juego = $this->juego();

        foreach ([$this->arbol('borra-a'), $this->arbol('borra-b')] as $arbol) {
            $limite = $this->limiteDe($juego, $arbol['banca'], 'bs', 300);

            $this->actingAs($principal, 'sanctum')
                ->deleteJson('/api/v1/limites/'.$limite->id, ['reason_code' => 'business_decision'])
                ->assertOk()
                ->assertJsonPath('message', 'Límite eliminado correctamente.');

            $this->assertDatabaseMissing('juego_limites', ['id' => $limite->id]);

            $evento = AuditEvent::query()
                ->where('action', 'game.limit_deleted')
                ->where('entity_id', $limite->id)
                ->firstOrFail();

            $this->assertSame('juego_limite', $evento->entity_type);
            $this->assertEquals(300.0, (float) $evento->before['limite_maximo']);
            $this->assertNull($evento->after);
            $this->assertSame('business_decision', $evento->reason_code);
            $this->assertSame($principal->id, (int) $evento->actor_id);
            $this->assertSame('user', $evento->actor_type);
            $this->assertContains('system_admin', $evento->actor_roles ?? []);
            $this->assertSame($arbol['banca']->id, (int) $evento->banca_id);
        }
    }

    public function test_la_banca_sigue_aplicando_y_eliminando_sus_propios_limites(): void
    {
        $arbol = $this->arbol('limites-negocio');
        $juego = $this->juego();
        $banca = $this->usuarioDeNegocio('banca', 'banca-limites@lotto.com', [
            'banca_id' => $arbol['banca']->id,
        ]);

        $this->actingAs($banca, 'sanctum')
            ->postJson('/api/v1/limites/batch', [
                'limites' => [
                    ['juego_id' => $juego->id, 'entidad_tipo' => 'banca', 'entidad_id' => $arbol['banca']->id, 'moneda' => 'bs', 'limite_maximo' => 400],
                ],
                'reason_code' => 'business_decision',
            ])
            ->assertCreated();

        $limite = JuegoLimite::query()
            ->where('juego_id', $juego->id)
            ->where('entidad_tipo', 'banca')
            ->where('entidad_id', $arbol['banca']->id)
            ->firstOrFail();

        $this->assertEquals(400.0, (float) $limite->limite_maximo);
        $this->assertSame(1, AuditEvent::where('action', 'game.limits_batch_updated')->count());

        $this->actingAs($banca, 'sanctum')
            ->deleteJson('/api/v1/limites/'.$limite->id, ['reason_code' => 'business_decision'])
            ->assertOk();

        $this->assertDatabaseMissing('juego_limites', ['id' => $limite->id]);
        $this->assertSame(1, AuditEvent::where('action', 'game.limit_deleted')->count());
    }

    private function juego(): Juego
    {
        return Juego::create([
            'name' => 'Juego de límites masivos',
            'slug' => 'juego-de-limites-masivos',
            'type' => 'animalitos',
            'active' => true,
        ]);
    }

    private function limiteDe(Juego $juego, Banca $banca, string $moneda, float $limiteMaximo): JuegoLimite
    {
        return JuegoLimite::create([
            'juego_id' => $juego->id,
            'entidad_tipo' => 'banca',
            'entidad_id' => $banca->id,
            'moneda' => $moneda,
            'limite_maximo' => $limiteMaximo,
        ]);
    }

    private function eventoDe(string $accion): AuditEvent
    {
        return AuditEvent::query()->where('action', $accion)->latest('id')->firstOrFail();
    }
}
