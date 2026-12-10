<?php

namespace Tests\Feature;

use App\Models\Taquilla;
use App\Models\Ticket;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * F3b-02 — histórico consistente: tickets anulados soft-deleted y tickets de
 * taquillas soft-deleted deben poder consultarse por el super.
 */
final class TicketHistoricoSoftDeletedTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    private function superUser(): User
    {
        return User::where('email', 'super@lotto.com')->firstOrFail();
    }

    private function ticket(Taquilla $taquilla, string $estado = 'pendiente'): Ticket
    {
        return Ticket::create([
            'taquilla_id' => $taquilla->id,
            'ticket_code' => 'THIS-'.uniqid(),
            'total_bs' => 10,
            'total_usd' => 0,
            'estado' => $estado,
        ]);
    }

    public function test_show_encuentra_un_ticket_anulado_soft_deleted(): void
    {
        $ticket = $this->ticket(Taquilla::where('code', 'TT001')->firstOrFail(), 'anulada');
        $ticket->delete();

        $this->actingAs($this->superUser(), 'sanctum')
            ->getJson('/api/v1/tickets/'.$ticket->id)
            ->assertOk()
            ->assertJsonPath('data.id', $ticket->id);
    }

    public function test_show_encuentra_un_ticket_de_taquilla_soft_deleted(): void
    {
        $taquilla = Taquilla::where('code', 'TT001')->firstOrFail();
        $ticket = $this->ticket($taquilla);
        $taquilla->delete();

        $this->actingAs($this->superUser(), 'sanctum')
            ->getJson('/api/v1/tickets/'.$ticket->id)
            ->assertOk()
            ->assertJsonPath('data.id', $ticket->id);
    }
}
