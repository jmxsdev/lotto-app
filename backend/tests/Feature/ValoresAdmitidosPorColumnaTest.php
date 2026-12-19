<?php

namespace Tests\Feature;

use App\Models\Taquilla;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * El conjunto de valores admitidos de cada columna de estado o tipo se
 * conserva íntegro: la base acepta cada valor vigente y rechaza cualquier
 * otro sin dejar rastro.
 */
class ValoresAdmitidosPorColumnaTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(DatabaseSeeder::class);
    }

    public function test_apuestas_admite_los_estados_vigentes_y_rechaza_los_demas(): void
    {
        $this->assertValoresAdmitidos(
            'apuestas',
            'estado',
            ['pendiente', 'pagada', 'anulada', 'perdida', 'vencido', 'ganadora'],
            fn (string $estado): int => $this->insertarApuesta($estado),
        );
    }

    public function test_tickets_admite_los_estados_vigentes_y_rechaza_los_demas(): void
    {
        $this->assertValoresAdmitidos(
            'tickets',
            'estado',
            ['pendiente', 'pagada', 'anulada', 'ganador', 'vencido'],
            fn (string $estado): int => $this->insertarTicket($estado),
        );
    }

    public function test_pagos_admite_los_tipos_vigentes_y_rechaza_los_demas(): void
    {
        $this->assertValoresAdmitidos(
            'pagos',
            'tipo',
            ['ingreso', 'egreso', 'devolucion'],
            fn (string $tipo): int => $this->insertarPago($tipo),
        );
    }

    /**
     * @param  array<int, string>  $valores
     */
    private function assertValoresAdmitidos(string $tabla, string $columna, array $valores, callable $insertar): void
    {
        foreach ($valores as $valor) {
            $id = $insertar($valor);

            $this->assertSame(
                $valor,
                DB::table($tabla)->where('id', $id)->value($columna),
                "La base debe conservar el valor admitido «{$valor}» en {$tabla}.{$columna}.",
            );
        }

        $filasAntes = DB::table($tabla)->count();
        $valorFuera = 'fuera_del_conjunto';

        try {
            DB::transaction(fn () => $insertar($valorFuera));

            $this->fail("La base aceptó «{$valorFuera}» en {$tabla}.{$columna}.");
        } catch (QueryException) {
            // Rechazo esperado: la restricción de la base manda.
        }

        $this->assertSame($filasAntes, DB::table($tabla)->count(), 'El rechazo no debe dejar filas nuevas.');
        $this->assertSame(0, DB::table($tabla)->where($columna, $valorFuera)->count());
    }

    private function insertarApuesta(string $estado): int
    {
        return (int) DB::table('apuestas')->insertGetId([
            'taquilla_id' => $this->taquillaId(),
            'juego_id' => $this->juegoId(),
            'exchange_rate_applied' => 1,
            'total_bs_equivalent' => 0,
            'estado' => $estado,
        ]);
    }

    private function insertarTicket(string $estado): int
    {
        return (int) DB::table('tickets')->insertGetId([
            'ticket_code' => strtoupper(bin2hex(random_bytes(8))),
            'taquilla_id' => $this->taquillaId(),
            'estado' => $estado,
        ]);
    }

    private function insertarPago(string $tipo): int
    {
        return (int) DB::table('pagos')->insertGetId([
            'taquilla_id' => $this->taquillaId(),
            'exchange_rate_applied' => 1,
            'tipo' => $tipo,
            'concepto' => 'concepto de prueba',
            'moneda' => 'bs',
            'created_by' => $this->usuarioId(),
        ]);
    }

    private function taquillaId(): int
    {
        return (int) (DB::table('taquillas')->value('id') ?? Taquilla::factory()->create()->id);
    }

    private function juegoId(): int
    {
        return (int) DB::table('juegos')->value('id');
    }

    private function usuarioId(): int
    {
        return (int) (DB::table('users')->value('id') ?? User::factory()->create()->id);
    }
}
