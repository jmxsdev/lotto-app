<?php

namespace Tests\Feature;

use App\Models\Apuesta;
use App\Models\AuditEvent;
use App\Models\DetalleApuesta;
use App\Models\Juego;
use App\Models\Pago;
use App\Models\Resultado;
use App\Models\Taquilla;
use App\Models\Ticket;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Tests\Concerns\EscenariosDeAlcanceGlobal;
use Tests\TestCase;

/**
 * Escritura financiera denegada al principal de sistema.
 *
 * Lo que fija este pin: el alcance global del principal de sistema es de
 * lectura sobre el dinero —ve apuestas, tickets y pagos de cualquier árbol—
 * pero no crea pagos ni anula apuestas ni tickets en ningún árbol. Cada
 * rechazo deja el estado intacto: sin filas de pago, sin devoluciones, sin
 * transición a `anulada`, sin soft-delete y sin eventos de auditoría. Los
 * actores de negocio conservan su escritura financiera.
 */
final class EscrituraFinancieraDenegadaAlPrincipalDeSistemaTest extends TestCase
{
    use EscenariosDeAlcanceGlobal;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    public function test_el_principal_de_sistema_no_paga_premios_de_ningun_arbol(): void
    {
        $principal = $this->principalDeSistema();
        $juego = $this->juego();

        foreach ([$this->arbol('pago-a'), $this->arbol('pago-b')] as $arbol) {
            [$apuesta, $detalle] = $this->apuestaGanadora($arbol['taquilla'], $juego);

            $this->actingAs($principal, 'sanctum')
                ->postJson('/api/v1/pagos', [
                    'apuesta_id' => $apuesta->id,
                    'tipo' => 'egreso',
                    'moneda' => 'bs',
                ])
                ->assertStatus(403)
                ->assertExactJson(['message' => 'No autorizado.']);

            $this->assertSame(0, Pago::where('apuesta_id', $apuesta->id)->count());
            $this->assertSame('ganadora', $apuesta->fresh()->estado);
            $this->assertNull($detalle->fresh()->premio_ganado);
            $this->assertSame(0, AuditEvent::where('action', 'pago.prize_paid')->count());
        }
    }

    public function test_la_banca_de_su_arbol_sigue_pagando_el_premio(): void
    {
        $arbol = $this->arbol('pago-negocio');
        [$apuesta] = $this->apuestaGanadora($arbol['taquilla'], $this->juego());
        $banca = $this->usuarioDeNegocio('banca', 'banca-paga@lotto.com', [
            'banca_id' => $arbol['banca']->id,
        ]);

        $this->actingAs($banca, 'sanctum')
            ->postJson('/api/v1/pagos', [
                'apuesta_id' => $apuesta->id,
                'tipo' => 'egreso',
                'moneda' => 'bs',
            ])
            ->assertCreated();

        $this->assertSame(1, Pago::where('apuesta_id', $apuesta->id)->where('tipo', 'egreso')->count());
        $this->assertSame('pagada', $apuesta->fresh()->estado);
        $this->assertSame(1, AuditEvent::where('action', 'pago.prize_paid')->count());
    }

    public function test_el_principal_de_sistema_no_anula_apuestas_sueltas_de_ningun_arbol(): void
    {
        $principal = $this->principalDeSistema();
        $juego = $this->juego();
        $vendedor = $this->usuarioDeNegocio('taquilla', 'vendedor-suelto@lotto.com');

        foreach ([$this->arbol('anula-suelta-a'), $this->arbol('anula-suelta-b')] as $arbol) {
            $apuesta = $this->lineaVendida(null, $arbol['taquilla'], $juego, $vendedor, 800);

            $this->actingAs($principal, 'sanctum')
                ->deleteJson('/api/v1/apuestas/'.$apuesta->id, ['motivo' => 'Intento del principal de sistema'])
                ->assertStatus(403)
                ->assertExactJson(['message' => 'No autorizado.']);

            $this->assertNotSoftDeleted('apuestas', ['id' => $apuesta->id]);
            $this->assertSame('pendiente', $apuesta->fresh()->estado);
            $this->assertSame(0, Pago::where('tipo', 'devolucion')->count());
            $this->assertSame(0, AuditEvent::whereIn('action', ['bet.voided', 'ticket.voided'])->count());
        }
    }

    public function test_el_principal_de_sistema_no_anula_tickets_de_ningun_arbol(): void
    {
        $principal = $this->principalDeSistema();
        $juego = $this->juego();
        $vendedor = $this->usuarioDeNegocio('taquilla', 'vendedor-ticket@lotto.com');

        foreach ([$this->arbol('anula-ticket-a'), $this->arbol('anula-ticket-b')] as $arbol) {
            $ticket = $this->ticketVendido($arbol['taquilla'], $juego, $vendedor);

            $this->actingAs($principal, 'sanctum')
                ->deleteJson('/api/v1/tickets/'.$ticket->id, ['motivo' => 'Intento del principal de sistema'])
                ->assertStatus(403)
                ->assertExactJson(['message' => 'No autorizado.']);

            $this->assertNotSoftDeleted('tickets', ['id' => $ticket->id]);
            $this->assertSame('pendiente', $ticket->fresh()->estado);
            $this->assertSame(0, Pago::where('tipo', 'devolucion')->count());
            $this->assertSame(0, AuditEvent::whereIn('action', ['bet.voided', 'ticket.voided'])->count());
        }
    }

    public function test_la_banca_de_su_arbol_sigue_anulando_su_ticket(): void
    {
        $arbol = $this->arbol('anula-negocio');
        $vendedor = $this->usuarioDeNegocio('taquilla', 'vendedor-negocio@lotto.com');
        $ticket = $this->ticketVendido($arbol['taquilla'], $this->juego(), $vendedor);
        $banca = $this->usuarioDeNegocio('banca', 'banca-anula@lotto.com', [
            'banca_id' => $arbol['banca']->id,
        ]);

        $this->actingAs($banca, 'sanctum')
            ->deleteJson('/api/v1/tickets/'.$ticket->id, ['motivo' => 'Corrección operativa'])
            ->assertOk();

        $this->assertSoftDeleted('tickets', ['id' => $ticket->id]);
        $this->assertSame('anulada', $ticket->fresh()->estado);
        $this->assertSame(1, Pago::where('tipo', 'devolucion')->count());
        $this->assertSame(1, AuditEvent::where('action', 'ticket.voided')->count());
        $this->assertSame(1, AuditEvent::where('action', 'bet.voided')->count());
    }

    public function test_el_principal_de_sistema_no_crea_apuestas_ni_tickets(): void
    {
        $principal = $this->principalDeSistema();
        $this->arbol('crea-denegado');
        $juego = $this->juego();

        $this->actingAs($principal, 'sanctum')
            ->postJson('/api/v1/apuestas', [
                'juego_id' => $juego->id,
                'combinacion' => ['animal' => 'perro', 'numero' => 5],
                'amount_bs' => 1800,
                'amount_usd' => 50,
                'sorteo_hora' => now()->addHours(2)->format('Y-m-d H:i:s'),
            ])
            ->assertStatus(403);

        $this->actingAs($principal, 'sanctum')
            ->postJson('/api/v1/tickets', [
                'lines' => [
                    [
                        'juego_id' => $juego->id,
                        'combinacion' => ['animal' => 'perro', 'numero' => 5],
                        'amount_bs' => 1800,
                        'amount_usd' => 0,
                    ],
                ],
            ])
            ->assertStatus(403);

        $this->assertSame(0, Apuesta::count());
        $this->assertSame(0, Ticket::count());
        $this->assertSame(0, Pago::count());
    }

    public function test_el_principal_de_sistema_conserva_la_lectura_de_apuestas_tickets_y_pagos(): void
    {
        $principal = $this->principalDeSistema();
        $juego = $this->juego();
        $vendedor = $this->usuarioDeNegocio('taquilla', 'vendedor-lectura@lotto.com');

        $arbolA = $this->arbol('lectura-a');
        $arbolB = $this->arbol('lectura-b');

        $apuestaA = $this->lineaVendida(null, $arbolA['taquilla'], $juego, $vendedor, 500);
        $apuestaB = $this->lineaVendida(null, $arbolB['taquilla'], $juego, $vendedor, 700);
        $ticketA = $this->ticketVendido($arbolA['taquilla'], $juego, $vendedor);
        $ticketB = $this->ticketVendido($arbolB['taquilla'], $juego, $vendedor);

        $this->actingAs($principal, 'sanctum')
            ->getJson('/api/v1/apuestas/'.$apuestaB->id)
            ->assertOk()
            ->assertJsonPath('data.id', $apuestaB->id);

        $this->actingAs($principal, 'sanctum')
            ->getJson('/api/v1/tickets/'.$ticketB->id)
            ->assertOk()
            ->assertJsonPath('data.id', $ticketB->id);

        $this->actingAs($principal, 'sanctum')
            ->getJson('/api/v1/pagos/'.$apuestaA->id)
            ->assertOk();

        $listadoApuestas = $this->actingAs($principal, 'sanctum')->getJson('/api/v1/apuestas');
        $listadoApuestas->assertOk();

        $idsApuestas = collect($listadoApuestas->json('data.data'))->pluck('id')->all();

        $this->assertContains($apuestaA->id, $idsApuestas);
        $this->assertContains($apuestaB->id, $idsApuestas);

        $listadoTickets = $this->actingAs($principal, 'sanctum')->getJson('/api/v1/tickets');
        $listadoTickets->assertOk();

        $idsTickets = collect($listadoTickets->json('data.data'))->pluck('id')->all();

        $this->assertContains($ticketA->id, $idsTickets);
        $this->assertContains($ticketB->id, $idsTickets);
    }

    public function test_las_abilities_de_escritura_financiera_niegan_al_principal_de_sistema(): void
    {
        $principal = $this->principalDeSistema();
        $arbol = $this->arbol('abilities');
        $vendedor = $this->usuarioDeNegocio('taquilla', 'vendedor-abilities@lotto.com');

        $apuesta = $this->lineaVendida(null, $arbol['taquilla'], $this->juego(), $vendedor, 500);
        $ticket = $this->ticketVendido($arbol['taquilla'], $this->juego(), $vendedor);

        $gate = Gate::forUser($principal);

        $this->assertTrue($gate->allows('view', $apuesta));
        $this->assertTrue($gate->allows('view', $ticket));
        $this->assertFalse($gate->allows('delete', $apuesta));
        $this->assertFalse($gate->allows('create', Apuesta::class));
        $this->assertFalse($gate->allows('delete', $ticket));
        $this->assertFalse($gate->allows('update', $ticket));
    }

    private function juego(): Juego
    {
        return Juego::where('slug', 'lotto-activo')->firstOrFail();
    }

    /**
     * Apuesta ganadora pagable, con su detalle sin premio.
     *
     * @return array{0: Apuesta, 1: DetalleApuesta}
     */
    private function apuestaGanadora(Taquilla $taquilla, Juego $juego): array
    {
        $resultado = Resultado::create([
            'juego_id' => $juego->id,
            'fecha_sorteo' => now(),
            'numeros_ganadores' => ['nombre_animal' => 'Perro', 'numero' => 5],
        ]);

        $apuesta = Apuesta::create([
            'taquilla_id' => $taquilla->id,
            'juego_id' => $juego->id,
            'resultado_id' => $resultado->id,
            'combinacion' => ['animal' => 'Perro', 'numero' => 5],
            'amount_bs' => 10,
            'amount_usd' => 0,
            'exchange_rate_applied' => 36.50,
            'total_bs_equivalent' => 10,
            'estado' => 'ganadora',
            'fecha_hora' => now(),
            'sorteo_hora' => now()->addHour(),
        ]);

        $detalle = DetalleApuesta::create([
            'apuesta_id' => $apuesta->id,
            'combinacion' => ['animal' => 'Perro', 'numero' => 5],
            'monto' => 10,
            'premio_ganado' => null,
            'premio_ganado_usd' => null,
        ]);

        return [$apuesta, $detalle];
    }

    /**
     * Línea vendida con su pago de ingreso, anulable dentro de la ventana.
     */
    private function lineaVendida(?Ticket $ticket, Taquilla $taquilla, Juego $juego, User $creador, float $montoBs): Apuesta
    {
        $apuesta = Apuesta::create([
            'taquilla_id' => $taquilla->id,
            'juego_id' => $juego->id,
            'ticket_id' => $ticket?->id,
            'combinacion' => ['animal' => 'perro', 'numero' => 5],
            'amount_bs' => $montoBs,
            'amount_usd' => 0,
            'exchange_rate_applied' => 36.50,
            'total_bs_equivalent' => $montoBs,
            'estado' => 'pendiente',
            'fecha_hora' => now(),
            'sorteo_hora' => now()->addHour(),
        ]);

        Pago::create([
            'taquilla_id' => $taquilla->id,
            'apuesta_id' => $apuesta->id,
            'amount_bs' => $montoBs,
            'amount_usd' => 0,
            'exchange_rate_applied' => 36.50,
            'tipo' => 'ingreso',
            'moneda' => 'bs',
            'metodo_pago' => 'efectivo',
            'concepto' => 'Compra de ticket',
            'created_by' => $creador->id,
        ]);

        return $apuesta;
    }

    private function ticketVendido(Taquilla $taquilla, Juego $juego, User $creador): Ticket
    {
        $ticket = Ticket::create([
            'taquilla_id' => $taquilla->id,
            'total_bs' => 800,
            'total_usd' => 0,
            'estado' => 'pendiente',
        ]);

        $this->lineaVendida($ticket, $taquilla, $juego, $creador, 800);

        return $ticket->fresh();
    }
}
