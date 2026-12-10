<?php

namespace Tests\Feature;

use App\Models\Apuesta;
use App\Models\Banca;
use App\Models\ContadorVenta;
use App\Models\ExchangeRate;
use App\Models\Grupo;
use App\Models\Juego;
use App\Models\JuegoLimite;
use App\Models\Taquilla;
use App\Models\Ticket;
use App\Models\User;
use App\Services\ApuestaService;
use App\Services\ContadorVentasService;
use App\Services\TicketAnulacionService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * F3b-06c — contador A: el acumulado es por entidad/juego/moneda y una venta
 * se rechaza si supera el límite efectivo de cualquiera de sus ancestros.
 */
final class ContadorVentasTest extends TestCase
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

    private function juego(): Juego
    {
        return Juego::where('slug', 'lotto-activo')->firstOrFail();
    }

    public function test_evaluar_y_registrar_es_atomico_y_acumulativo(): void
    {
        $banca = Banca::where('code', 'BT001')->firstOrFail();
        $juego = $this->juego();

        $service = app(ContadorVentasService::class);

        $primera = $service->evaluarYRegistrar('banca', (int) $banca->id, (int) $juego->id, 'bs', 6_000, 10_000);
        $this->assertTrue($primera->esPermitido());

        $rechazada = $service->evaluarYRegistrar('banca', (int) $banca->id, (int) $juego->id, 'bs', 5_000, 10_000);
        $this->assertFalse($rechazada->esPermitido());

        $this->assertSame(6_000, (int) ContadorVenta::where([
            'entidad_tipo' => 'banca',
            'entidad_id' => $banca->id,
            'juego_id' => $juego->id,
            'moneda' => 'bs',
        ])->value('acumulado_centavos'));

        $ultima = $service->evaluarYRegistrar('banca', (int) $banca->id, (int) $juego->id, 'bs', 4_000, 10_000);
        $this->assertTrue($ultima->esPermitido());
    }

    public function test_revertir_libera_el_acumulado_de_una_venta_anulada(): void
    {
        $banca = Banca::where('code', 'BT001')->firstOrFail();
        $juego = $this->juego();
        $service = app(ContadorVentasService::class);

        $service->evaluarYRegistrar('banca', (int) $banca->id, (int) $juego->id, 'bs', 6_000, 10_000);
        $service->revertir('banca', (int) $banca->id, (int) $juego->id, 'bs', 6_000);

        $this->assertSame(0, (int) ContadorVenta::where([
            'entidad_tipo' => 'banca',
            'entidad_id' => $banca->id,
            'juego_id' => $juego->id,
            'moneda' => 'bs',
        ])->value('acumulado_centavos'));

        $this->assertTrue(
            $service->evaluarYRegistrar('banca', (int) $banca->id, (int) $juego->id, 'bs', 10_000, 10_000)->esPermitido()
        );
    }

    public function test_anular_la_venta_libera_el_contador(): void
    {
        ExchangeRate::create([
            'rate' => 36.50,
            'base_currency' => 'USD',
            'reference_date' => now(),
            'set_by' => $this->superUser()->id,
            'is_active' => true,
        ]);

        $juego = Juego::where('slug', 'monje-millonario')->firstOrFail();
        $banca = Banca::where('code', 'BT001')->firstOrFail();
        $taquilla = Taquilla::where('code', 'TT001')->firstOrFail();

        JuegoLimite::where('juego_id', $juego->id)
            ->where('banca_id', $banca->id)
            ->where('moneda', 'bs')
            ->where(function ($query): void {
                $query->whereNotNull('grupo_id')->orWhereNotNull('taquilla_id');
            })
            ->delete();

        JuegoLimite::updateOrCreate([
            'juego_id' => $juego->id,
            'banca_id' => $banca->id,
            'grupo_id' => null,
            'taquilla_id' => null,
            'moneda' => 'bs',
        ], ['limite_minimo' => 0, 'limite_maximo' => 100]);

        $combinacion = ['animal' => 'Tucán', 'numero' => 42];
        $sorteo = now()->addDays(3)->toDateString().' 13:00:00';
        $service = app(ApuestaService::class);

        $apuesta = $service->createApuesta([
            'juego_id' => $juego->id,
            'combinacion' => $combinacion,
            'amount_bs' => 60,
            'amount_usd' => 0,
            'sorteo_hora' => $sorteo,
        ], (int) $taquilla->id, (int) $this->superUser()->id);

        $this->assertSame(6_000, (int) ContadorVenta::where([
            'entidad_tipo' => 'banca',
            'entidad_id' => $banca->id,
            'juego_id' => $juego->id,
            'moneda' => 'bs',
        ])->value('acumulado_centavos'));

        app(TicketAnulacionService::class)->anularApuestaSuelta(
            $apuesta,
            $this->superUser(),
            ['motivo' => 'Error del operador'],
        );

        $this->assertSame(0, (int) ContadorVenta::where([
            'entidad_tipo' => 'banca',
            'entidad_id' => $banca->id,
            'juego_id' => $juego->id,
            'moneda' => 'bs',
        ])->value('acumulado_centavos'));

        $service->createApuesta([
            'juego_id' => $juego->id,
            'combinacion' => $combinacion,
            'amount_bs' => 100,
            'amount_usd' => 0,
            'sorteo_hora' => $sorteo,
        ], (int) $taquilla->id, (int) $this->superUser()->id);
    }

    public function test_anular_ticket_revierte_los_contadores_de_sus_lineas(): void
    {
        $banca = Banca::where('code', 'BT001')->firstOrFail();
        $taquilla = Taquilla::where('code', 'TT001')->firstOrFail();
        $juego = $this->juego();
        $service = app(ContadorVentasService::class);

        JuegoLimite::updateOrCreate([
            'juego_id' => $juego->id,
            'banca_id' => $banca->id,
            'grupo_id' => null,
            'taquilla_id' => null,
            'moneda' => 'bs',
        ], ['limite_minimo' => 0, 'limite_maximo' => 1_000]);

        $service->evaluarYRegistrar('banca', (int) $banca->id, (int) $juego->id, 'bs', 10_000, 100_000);
        $service->evaluarYRegistrar('banca', (int) $banca->id, (int) $juego->id, 'bs', 20_000, 100_000);

        $ticket = Ticket::create([
            'taquilla_id' => $taquilla->id,
            'ticket_code' => 'CNT-TICKET',
            'total_bs' => 300,
            'total_usd' => 0,
            'estado' => 'pendiente',
        ]);

        foreach ([100, 200] as $monto) {
            Apuesta::create([
                'taquilla_id' => $taquilla->id,
                'juego_id' => $juego->id,
                'ticket_id' => $ticket->id,
                'combinacion' => ['animal' => 'Tucán', 'numero' => 42],
                'amount_bs' => $monto,
                'amount_usd' => 0,
                'exchange_rate_applied' => 36.50,
                'total_bs_equivalent' => $monto,
                'estado' => 'pendiente',
                'fecha_hora' => now(),
                'sorteo_hora' => now()->addHour(),
            ]);
        }

        app(TicketAnulacionService::class)->anularTicket(
            $ticket,
            $this->superUser(),
            ['motivo' => 'Error del operador'],
        );

        $this->assertSame(0, (int) ContadorVenta::where([
            'entidad_tipo' => 'banca',
            'entidad_id' => $banca->id,
            'juego_id' => $juego->id,
            'moneda' => 'bs',
        ])->value('acumulado_centavos'));
    }

    public function test_revertir_ignora_limites_sin_maximo(): void
    {
        $banca = Banca::where('code', 'BT001')->firstOrFail();
        $taquilla = Taquilla::where('code', 'TT001')->firstOrFail();
        $juego = $this->juego();
        $service = app(ContadorVentasService::class);

        // Venta anterior con máximo: acumuló 5.000 centavos.
        JuegoLimite::updateOrCreate([
            'juego_id' => $juego->id,
            'banca_id' => $banca->id,
            'grupo_id' => null,
            'taquilla_id' => null,
            'moneda' => 'bs',
        ], ['limite_minimo' => 0, 'limite_maximo' => 1_000]);

        $service->evaluarYRegistrar('banca', (int) $banca->id, (int) $juego->id, 'bs', 5_000, 100_000);

        // Al límite se le quita el máximo: la venta siguiente no se acumula.
        JuegoLimite::where([
            'juego_id' => $juego->id,
            'banca_id' => $banca->id,
            'grupo_id' => null,
            'taquilla_id' => null,
            'moneda' => 'bs',
        ])->update(['limite_maximo' => null]);

        $apuesta = Apuesta::create([
            'taquilla_id' => $taquilla->id,
            'juego_id' => $juego->id,
            'combinacion' => ['animal' => 'Tucán', 'numero' => 7],
            'amount_bs' => 1_000,
            'amount_usd' => 0,
            'exchange_rate_applied' => 36.50,
            'total_bs_equivalent' => 1_000,
            'estado' => 'pendiente',
            'fecha_hora' => now(),
            'sorteo_hora' => now()->addHour(),
        ]);

        app(ApuestaService::class)->revertirContadores($apuesta);

        // La anulación no debe restar un acumulado que esa venta nunca sumó.
        $this->assertSame(5_000, (int) ContadorVenta::where([
            'entidad_tipo' => 'banca',
            'entidad_id' => $banca->id,
            'juego_id' => $juego->id,
            'moneda' => 'bs',
        ])->value('acumulado_centavos'));
    }

    public function test_la_venta_incrementa_el_contador_y_la_siguiente_se_rechaza_si_no_cabe(): void
    {
        ExchangeRate::create([
            'rate' => 36.50,
            'base_currency' => 'USD',
            'reference_date' => now(),
            'set_by' => $this->superUser()->id,
            'is_active' => true,
        ]);

        $juego = Juego::where('slug', 'monje-millonario')->firstOrFail();
        $banca = Banca::where('code', 'BT001')->firstOrFail();
        $grupo = Grupo::where('code', 'GT001')->firstOrFail();
        $taquilla = Taquilla::where('code', 'TT001')->firstOrFail();

        // El seeder trae límites por grupo/taquilla con mínimo 3600. Para
        // probar solo el techo acumulado de la banca se eliminan esos
        // overrides y se deja la banca como límite efectivo.
        JuegoLimite::where('juego_id', $juego->id)
            ->where('banca_id', $banca->id)
            ->where('moneda', 'bs')
            ->where(function ($query): void {
                $query->whereNotNull('grupo_id')->orWhereNotNull('taquilla_id');
            })
            ->delete();

        JuegoLimite::updateOrCreate([
            'juego_id' => $juego->id,
            'banca_id' => $banca->id,
            'grupo_id' => null,
            'taquilla_id' => null,
            'moneda' => 'bs',
        ], ['limite_minimo' => 0, 'limite_maximo' => 100]);

        $combinacion = ['animal' => 'Tucán', 'numero' => 42];
        $sorteo = now()->addDays(3)->toDateString().' 13:00:00';

        $service = app(ApuestaService::class);

        $service->createApuesta([
            'juego_id' => $juego->id,
            'combinacion' => $combinacion,
            'amount_bs' => 60,
            'amount_usd' => 0,
            'sorteo_hora' => $sorteo,
        ], (int) $taquilla->id, (int) $this->superUser()->id);

        $this->assertSame(6_000, (int) ContadorVenta::where([
            'entidad_tipo' => 'banca',
            'entidad_id' => $banca->id,
            'juego_id' => $juego->id,
            'moneda' => 'bs',
        ])->value('acumulado_centavos'));

        try {
            $service->createApuesta([
                'juego_id' => $juego->id,
                'combinacion' => $combinacion,
                'amount_bs' => 50,
                'amount_usd' => 0,
                'sorteo_hora' => $sorteo,
            ], (int) $taquilla->id, (int) $this->superUser()->id);

            $this->fail('La segunda venta debía rechazarse por el límite acumulado.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('límite acumulado', $e->getMessage());
        }

        $this->assertSame(1, Apuesta::count());
    }
}
