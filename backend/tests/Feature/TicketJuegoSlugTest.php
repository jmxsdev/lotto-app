<?php

namespace Tests\Feature;

use App\Models\Apuesta;
use App\Models\Juego;
use App\Models\Taquilla;
use App\Models\Ticket;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * La venta resuelve el juego por `slug`, no por el id numérico del catálogo
 * embebido. Una BD fresca (ids contiguos) no debe poder vender otro juego.
 *
 * Contrato aditivo: `juego_slug` gana sobre `juego_id` cuando ambos viajan
 * (la taquilla nueva manda los dos por compatibilidad); sin slug, el contrato
 * legacy por id sigue vigente para las taquillas ya instaladas.
 */
class TicketJuegoSlugTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        Carbon::setTestNow('2026-12-02 15:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function taquillaUser(): User
    {
        $taquilla = Taquilla::factory()->create();
        $taquilla->update(['mac_address' => 'AA:BB:CC:DD:EE:FF']);

        $user = User::factory()->create(['taquilla_id' => $taquilla->id]);
        $user->assignRole('taquilla');

        return $user;
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function linea(array $overrides = []): array
    {
        return array_merge([
            'combinacion' => ['animal' => 'perro', 'numero' => 5],
            'amount_bs' => 1800,
            'amount_usd' => 0,
            'sorteo_hora' => now()->addHour()->format('Y-m-d H:i:s'),
        ], $overrides);
    }

    /**
     * @param  array<int, array<string, mixed>>  $lines
     */
    private function postTicket(User $user, array $lines): TestResponse
    {
        return $this->withHeaders(['X-Device-MAC' => 'AA:BB:CC:DD:EE:FF'])
            ->actingAs($user, 'sanctum')
            ->postJson('/api/v1/tickets', [
                'metodo_pago' => 'efectivo',
                'lines' => $lines,
            ]);
    }

    public function test_el_slug_gana_al_id_aunque_el_id_apunte_a_otro_juego(): void
    {
        $user = $this->taquillaUser();
        $animalitos = Juego::where('slug', 'lotto-activo')->firstOrFail();
        $tripletas = Juego::where('slug', 'triple-zulia')->firstOrFail();

        $response = $this->postTicket($user, [
            $this->linea([
                // El catálogo embebido manda ids estables de producción; una BD
                // fresca los corre. `juego_slug` es la identidad real.
                'juego_id' => $tripletas->id,
                'juego_slug' => $animalitos->slug,
            ]),
        ]);

        $response->assertStatus(201);
        $this->assertSame($animalitos->id, Apuesta::firstOrFail()->juego_id);
    }

    public function test_slug_inexistente_rechaza_el_ticket_completo_sin_persistir(): void
    {
        $user = $this->taquillaUser();
        $animalitos = Juego::where('slug', 'lotto-activo')->firstOrFail();

        $response = $this->postTicket($user, [
            $this->linea([
                'juego_id' => $animalitos->id,
                'juego_slug' => 'juego-fantasma',
            ]),
        ]);

        $response->assertStatus(422);
        $response->assertJsonPath('message', 'Juego no encontrado: juego-fantasma.');
        $this->assertSame(0, Ticket::count());
        $this->assertSame(0, Apuesta::count());
    }

    public function test_sin_slug_la_taquilla_legacy_sigue_vendiendo_por_id(): void
    {
        $user = $this->taquillaUser();
        $animalitos = Juego::where('slug', 'lotto-activo')->firstOrFail();

        $response = $this->postTicket($user, [
            $this->linea(['juego_id' => $animalitos->id]),
        ]);

        $response->assertStatus(201);
        $this->assertSame($animalitos->id, Apuesta::firstOrFail()->juego_id);
    }

    public function test_apuesta_individual_acepta_juego_slug(): void
    {
        $user = $this->taquillaUser();
        $animalitos = Juego::where('slug', 'lotto-activo')->firstOrFail();
        $tripletas = Juego::where('slug', 'triple-zulia')->firstOrFail();

        $response = $this->withHeaders(['X-Device-MAC' => 'AA:BB:CC:DD:EE:FF'])
            ->actingAs($user, 'sanctum')
            ->postJson('/api/v1/apuestas', $this->linea([
                'juego_id' => $tripletas->id,
                'juego_slug' => $animalitos->slug,
            ]));

        $response->assertStatus(201);
        $this->assertSame($animalitos->id, Apuesta::firstOrFail()->juego_id);
    }

    public function test_ticket_sin_slug_ni_id_es_rechazado(): void
    {
        $user = $this->taquillaUser();

        $response = $this->postTicket($user, [$this->linea()]);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors('lines.0.juego_slug');
        $this->assertSame(0, Ticket::count());
        $this->assertSame(0, Apuesta::count());
    }

    public function test_apuesta_sin_slug_ni_id_es_rechazada(): void
    {
        $user = $this->taquillaUser();

        $response = $this->withHeaders(['X-Device-MAC' => 'AA:BB:CC:DD:EE:FF'])
            ->actingAs($user, 'sanctum')
            ->postJson('/api/v1/apuestas', $this->linea());

        $response->assertStatus(422);
        $response->assertJsonValidationErrors('juego');
        $this->assertSame(0, Apuesta::count());
    }

    public function test_juego_id_legacy_inexistente_no_persiste(): void
    {
        $user = $this->taquillaUser();

        $response = $this->postTicket($user, [
            $this->linea(['juego_id' => 999999]),
        ]);

        $response->assertStatus(422);
        $response->assertJsonPath('message', 'Juego no encontrado: indique juego_slug o un juego_id válido.');
        $this->assertSame(0, Ticket::count());
        $this->assertSame(0, Apuesta::count());
    }

    public function test_linea_malformada_es_rechazada_sin_500(): void
    {
        $user = $this->taquillaUser();

        // Antes de `lines.* => array`, un escalar pasaba las reglas nullable y
        // rompía el foreach con TypeError (500).
        $response = $this->postTicket($user, ['no-es-una-linea']);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors('lines.0');
        $this->assertSame(0, Ticket::count());
    }
}
