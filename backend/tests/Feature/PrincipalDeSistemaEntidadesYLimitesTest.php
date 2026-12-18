<?php

namespace Tests\Feature;

use App\Models\Agencia;
use App\Models\Apuesta;
use App\Models\AuditEvent;
use App\Models\Banca;
use App\Models\CierreCaja;
use App\Models\Grupo;
use App\Models\Juego;
use App\Models\Taquilla;
use App\Models\Ticket;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Tests\Concerns\EscenariosDeAlcanceGlobal;
use Tests\TestCase;

/**
 * Entidades, listados y límites de cualquier árbol desde el principal de
 * sistema.
 *
 * Lo que fija este pin: los listados de entidades (incluido masters) y los de
 * negocio (apuestas, tickets y visor de auditoría) devuelven las filas de
 * todos los árboles, y la lectura, la edición y el borrado de una entidad de
 * cada tipo funcionan en dos árboles distintos sin que una ability de listado
 * ni una rama legacy por rol lo nieguen. Los roles de negocio no cambian.
 */
final class PrincipalDeSistemaEntidadesYLimitesTest extends TestCase
{
    use EscenariosDeAlcanceGlobal;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    public function test_los_listados_de_entidades_muestran_los_dos_arboles(): void
    {
        $principal = $this->principalDeSistema();
        $arbolA = $this->arbol('listado-a');
        $arbolB = $this->arbol('listado-b');

        $rutas = [
            '/api/v1/bancas' => ['banca', $arbolA['banca']->id, $arbolB['banca']->id],
            '/api/v1/grupos' => ['grupo', $arbolA['grupo']->id, $arbolB['grupo']->id],
            '/api/v1/agencias' => ['agencia', $arbolA['agencia']->id, $arbolB['agencia']->id],
            '/api/v1/taquillas' => ['taquilla', $arbolA['taquilla']->id, $arbolB['taquilla']->id],
        ];

        foreach ($rutas as $ruta => [$tipo, $idA, $idB]) {
            $response = $this->actingAs($principal, 'sanctum')->getJson($ruta);

            $response->assertOk();

            $ids = collect($response->json())->pluck('id')->all();

            $this->assertContains($idA, $ids, "El listado de {$tipo} debe incluir el árbol A.");
            $this->assertContains($idB, $ids, "El listado de {$tipo} debe incluir el árbol B.");
        }

        $masters = $this->actingAs($principal, 'sanctum')->getJson('/api/v1/masters');

        $masters->assertOk();

        $idsMasters = collect($masters->json('data'))->pluck('id')->all();

        $this->assertContains($arbolA['master']->id, $idsMasters);
        $this->assertContains($arbolB['master']->id, $idsMasters);
    }

    public function test_las_abilities_de_listado_no_niegan_al_principal_de_sistema(): void
    {
        $principal = $this->principalDeSistema();

        foreach ([Banca::class, Grupo::class, Agencia::class, Taquilla::class, Ticket::class, CierreCaja::class] as $modelo) {
            $this->assertTrue(
                Gate::forUser($principal)->allows('viewAny', $modelo),
                "El principal de sistema debe poder listar {$modelo}."
            );
        }
    }

    public function test_ve_una_entidad_de_cada_tipo_en_dos_arboles(): void
    {
        $principal = $this->principalDeSistema();
        $arbolA = $this->arbol('ver-a');
        $arbolB = $this->arbol('ver-b');

        foreach (['banca', 'grupo', 'agencia', 'taquilla'] as $tipo) {
            foreach ([$arbolA, $arbolB] as $arbol) {
                $this->actingAs($principal, 'sanctum')
                    ->getJson("/api/v1/{$tipo}s/".$arbol[$tipo]->id)
                    ->assertOk();
            }
        }
    }

    public function test_edita_una_entidad_de_cada_tipo_en_dos_arboles(): void
    {
        $principal = $this->principalDeSistema();
        $arbolA = $this->arbol('edita-ent-a');
        $arbolB = $this->arbol('edita-ent-b');

        foreach (['banca', 'grupo', 'agencia', 'taquilla'] as $tipo) {
            foreach (['A' => $arbolA, 'B' => $arbolB] as $sufijo => $arbol) {
                $nombre = ucfirst($tipo).' editada '.$sufijo;

                $this->actingAs($principal, 'sanctum')
                    ->putJson("/api/v1/{$tipo}s/".$arbol[$tipo]->id, ['name' => $nombre])
                    ->assertOk();

                $this->assertSame($nombre, $arbol[$tipo]->fresh()->name);
            }
        }
    }

    public function test_elimina_una_entidad_hoja_de_cada_tipo_en_dos_arboles(): void
    {
        $principal = $this->principalDeSistema();
        $arbolA = $this->arbol('borra-ent-a');
        $arbolB = $this->arbol('borra-ent-b');

        foreach (['A' => $arbolA, 'B' => $arbolB] as $sufijo => $arbol) {
            $bancaHoja = Banca::factory()->create([
                'master_id' => $arbol['master']->id,
                'code' => 'BH-'.$sufijo,
            ]);
            $grupoHoja = Grupo::factory()->create([
                'banca_id' => $arbol['banca']->id,
                'code' => 'GH-'.$sufijo,
            ]);
            $agenciaHoja = Agencia::factory()->create([
                'grupo_id' => $arbol['grupo']->id,
                'code' => 'AH-'.$sufijo,
            ]);
            $taquillaHoja = Taquilla::factory()->create([
                'grupo_id' => $arbol['grupo']->id,
                'agencia_id' => $arbol['agencia']->id,
                'code' => 'TH-'.$sufijo,
            ]);

            $this->actingAs($principal, 'sanctum')
                ->deleteJson('/api/v1/taquillas/'.$taquillaHoja->id, ['reason_code' => 'business_decision'])
                ->assertOk();
            $this->actingAs($principal, 'sanctum')
                ->deleteJson('/api/v1/agencias/'.$agenciaHoja->id, ['reason_code' => 'business_decision'])
                ->assertOk();
            $this->actingAs($principal, 'sanctum')
                ->deleteJson('/api/v1/grupos/'.$grupoHoja->id, ['reason_code' => 'business_decision'])
                ->assertOk();
            $this->actingAs($principal, 'sanctum')
                ->deleteJson('/api/v1/bancas/'.$bancaHoja->id, ['reason_code' => 'business_decision'])
                ->assertOk();

            $this->assertSoftDeleted('taquillas', ['id' => $taquillaHoja->id]);
            $this->assertSoftDeleted('agencias', ['id' => $agenciaHoja->id]);
            $this->assertSoftDeleted('grupos', ['id' => $grupoHoja->id]);
            $this->assertSoftDeleted('bancas', ['id' => $bancaHoja->id]);

            // El borrado deja su evidencia con la identidad del actor de sistema.
            $evento = AuditEvent::query()
                ->where('action', 'banca.deleted')
                ->where('entity_id', $bancaHoja->id)
                ->first();

            $this->assertNotNull($evento, 'El borrado de la banca debe dejar su evento.');
            $this->assertSame('user', $evento->actor_type);
            $this->assertSame($principal->id, (int) $evento->actor_id);
            $this->assertContains('system_admin', $evento->actor_roles ?? []);
        }
    }

    public function test_gestiona_limites_de_entidades_de_dos_arboles(): void
    {
        $principal = $this->principalDeSistema();
        $arbolA = $this->arbol('limite-a');
        $arbolB = $this->arbol('limite-b');

        $juego = Juego::create([
            'name' => 'Juego de límites',
            'slug' => 'juego-de-limites',
            'type' => 'animalitos',
            'active' => true,
        ]);

        foreach ([$arbolA['banca'], $arbolB['banca']] as $banca) {
            // El alta de un límite nuevo responde 201 y su edición 200.
            $this->actingAs($principal, 'sanctum')
                ->putJson('/api/v1/limites/'.$juego->id, [
                    'entidad_tipo' => 'banca',
                    'entidad_id' => $banca->id,
                    'moneda' => 'bs',
                    'limite_maximo' => 500,
                    'reason_code' => 'business_decision',
                ])
                ->assertSuccessful();

            $this->assertDatabaseHas('juego_limites', [
                'juego_id' => $juego->id,
                'entidad_tipo' => 'banca',
                'entidad_id' => $banca->id,
                'moneda' => 'bs',
            ]);
        }

        $this->actingAs($principal, 'sanctum')
            ->getJson('/api/v1/limites/'.$juego->id)
            ->assertOk();
    }

    public function test_los_listados_de_apuestas_y_tickets_muestran_los_dos_arboles(): void
    {
        $principal = $this->principalDeSistema();
        $arbolA = $this->arbol('apuestas-a');
        $arbolB = $this->arbol('apuestas-b');

        $juego = Juego::create([
            'name' => 'Juego de apuestas',
            'slug' => 'juego-de-apuestas',
            'type' => 'animalitos',
            'active' => true,
        ]);

        $apuestaA = $this->apuestaDe($arbolA['taquilla'], $juego);
        $apuestaB = $this->apuestaDe($arbolB['taquilla'], $juego);

        $ticketA = Ticket::create([
            'ticket_code' => 'TC-A',
            'taquilla_id' => $arbolA['taquilla']->id,
            'total_bs' => 10,
            'total_usd' => 0,
            'estado' => 'pendiente',
        ]);

        $ticketB = Ticket::create([
            'ticket_code' => 'TC-B',
            'taquilla_id' => $arbolB['taquilla']->id,
            'total_bs' => 10,
            'total_usd' => 0,
            'estado' => 'pendiente',
        ]);

        $apuestas = $this->actingAs($principal, 'sanctum')->getJson('/api/v1/apuestas');

        $apuestas->assertOk();

        $idsApuestas = collect($apuestas->json('data.data'))->pluck('id')->all();

        $this->assertContains($apuestaA->id, $idsApuestas);
        $this->assertContains($apuestaB->id, $idsApuestas);

        $tickets = $this->actingAs($principal, 'sanctum')->getJson('/api/v1/tickets');

        $tickets->assertOk();

        $idsTickets = collect($tickets->json('data.data'))->pluck('id')->all();

        $this->assertContains($ticketA->id, $idsTickets);
        $this->assertContains($ticketB->id, $idsTickets);
    }

    public function test_el_visor_de_auditoria_muestra_eventos_de_los_dos_arboles(): void
    {
        $principal = $this->principalDeSistema();
        $arbolA = $this->arbol('auditoria-a');
        $arbolB = $this->arbol('auditoria-b');

        foreach (['A' => $arbolA, 'B' => $arbolB] as $sufijo => $arbol) {
            $banca = $this->usuarioDeNegocio('banca', 'banca-auditoria-'.strtolower($sufijo).'@lotto.com', [
                'banca_id' => $arbol['banca']->id,
            ]);

            $this->actingAs($banca, 'sanctum')
                ->putJson('/api/v1/entidades/banca/'.$arbol['banca']->id.'/configuracion', [
                    'valores' => ['tiempo_eliminacion' => 5],
                    'reason_code' => 'business_decision',
                ])
                ->assertOk();
        }

        $response = $this->actingAs($principal, 'sanctum')->getJson('/api/v1/audit-events');

        $response->assertOk();

        $bancas = collect($response->json('data'))
            ->where('action', 'entity.config_updated')
            ->pluck('scope.banca_id')
            ->all();

        $this->assertContains($arbolA['banca']->id, $bancas);
        $this->assertContains($arbolB['banca']->id, $bancas);
    }

    private function apuestaDe(Taquilla $taquilla, Juego $juego): Apuesta
    {
        return Apuesta::create([
            'taquilla_id' => $taquilla->id,
            'juego_id' => $juego->id,
            'combinacion' => ['animal' => 'Perro', 'numero' => 5],
            'amount_bs' => 100,
            'amount_usd' => 0,
            'exchange_rate_applied' => 36.50,
            'total_bs_equivalent' => 100,
            'estado' => 'pendiente',
            'fecha_hora' => now(),
            'sorteo_hora' => now()->addHour(),
        ]);
    }
}
