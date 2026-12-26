<?php

namespace Tests\Feature;

use App\Models\Agencia;
use App\Models\Apuesta;
use App\Models\Banca;
use App\Models\DetalleApuesta;
use App\Models\Grupo;
use App\Models\Juego;
use App\Models\Master;
use App\Models\Pago;
use App\Models\Participacion;
use App\Models\Taquilla;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * D-13 — consulta de participación por juego.
 *
 * Los porcentajes son relativos al padre: la cadena 10% -> 40% -> 50% -> 50%
 * -> 50% deja a la taquilla con 0,5% efectivo del total. El gasto usa premios
 * devengados, atribuidos al período del sorteo de la apuesta. La consulta
 * asignada reparte la ganancia total del sistema; la generada reparte solo
 * la ganancia del subárbol consultado. Ninguna persiste distribuciones.
 */
final class ParticipacionConsultaApiTest extends TestCase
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

    private function juegoId(): int
    {
        return (int) Juego::where('slug', 'lotto-activo')->value('id');
    }

    private function asignar(string $padreTipo, int $padreId, string $hijoTipo, int $hijoId, int $bps): void
    {
        Participacion::create([
            'padre_tipo' => $padreTipo,
            'padre_id' => $padreId,
            'hijo_tipo' => $hijoTipo,
            'hijo_id' => $hijoId,
            'juego_id' => null,
            'porcentaje_bps' => $bps,
            'vigente_desde' => '2025-01-01 00:00:00',
            'vigente_hasta' => null,
        ]);
    }

    public function test_consulta_reparte_la_ganancia_y_atribuye_premios_al_sorteo(): void
    {
        $super = $this->superUser();
        $superId = (int) $super->operador->entidad->id;
        $master = Master::where('super_master_id', $superId)->firstOrFail();
        $banca = Banca::where('code', 'BT001')->firstOrFail();
        $grupo = Grupo::where('code', 'GT001')->firstOrFail();
        $agencia = Agencia::where('code', 'LT001')->firstOrFail();
        $taquilla = Taquilla::where('code', 'TT001')->firstOrFail();
        $taquilla->update(['agencia_id' => $agencia->id, 'active' => true]);

        $this->asignar('super_master', $superId, 'master', (int) $master->id, 1_000);
        $this->asignar('master', (int) $master->id, 'banca', (int) $banca->id, 4_000);
        $this->asignar('banca', (int) $banca->id, 'grupo', (int) $grupo->id, 5_000);
        $this->asignar('grupo', (int) $grupo->id, 'agencia', (int) $agencia->id, 5_000);
        $this->asignar('agencia', (int) $agencia->id, 'taquilla', (int) $taquilla->id, 5_000);

        $juegoId = $this->juegoId();

        $apuesta = Apuesta::create([
            'taquilla_id' => $taquilla->id,
            'juego_id' => $juegoId,
            'combinacion' => ['animal' => 'Perro'],
            'amount_bs' => 1_000,
            'amount_usd' => 0,
            'exchange_rate_applied' => 36.50,
            'total_bs_equivalent' => 1_000,
            'estado' => 'pendiente',
            'fecha_hora' => '2026-01-15 10:00:00',
            'sorteo_hora' => '2026-01-15 13:00:00',
        ]);

        // El premio queda registrado al ganar, aunque el pago se haga después.
        DetalleApuesta::create([
            'apuesta_id' => $apuesta->id,
            'combinacion' => ['animal' => 'Perro'],
            'monto' => 1_000,
            'premio_ganado' => 400,
            'premio_ganado_usd' => null,
        ]);

        // El pago se hace después (fecha real de creación), pero la apuesta es
        // de enero: la consulta de enero debe restarlo.
        Pago::create([
            'taquilla_id' => $taquilla->id,
            'apuesta_id' => $apuesta->id,
            'amount_bs' => 400,
            'amount_usd' => 0,
            'exchange_rate_applied' => 36.50,
            'tipo' => 'egreso',
            'moneda' => 'bs',
            'concepto' => 'Premio',
            'created_by' => $super->id,
        ]);

        $response = $this->actingAs($super, 'sanctum')->getJson(
            '/api/v1/participaciones/consulta?'
            .'tipo=super_master&id='.$superId
            .'&desde=2026-01-01&hasta=2026-01-31'
            .'&moneda=bs&juego_id='.$juegoId,
        );

        $response->assertOk()
            ->assertJsonPath('resumen.ventas', '1000.00')
            ->assertJsonPath('resumen.premios', '400.00')
            ->assertJsonPath('resumen.ganancia', '600.00');

        $filas = collect($response->json('distribucion'));

        $this->assertSame(540.0, (float) $filas->firstWhere('entidad.tipo', 'super_master')['monto']);
        $this->assertSame(36.0, (float) $filas->firstWhere('entidad.tipo', 'master')['monto']);
        $this->assertSame(12.0, (float) $filas->firstWhere('entidad.tipo', 'banca')['monto']);
        $this->assertSame(6.0, (float) $filas->firstWhere('entidad.tipo', 'grupo')['monto']);
        $this->assertSame(3.0, (float) $filas->firstWhere('entidad.tipo', 'agencia')['monto']);
        $this->assertSame(3.0, (float) $filas->firstWhere('entidad.tipo', 'taquilla')['monto']);
    }

    public function test_premio_vencido_resta_en_la_ganancia_pero_no_se_muestra(): void
    {
        $super = $this->superUser();
        $superId = (int) $super->operador->entidad->id;
        $master = Master::where('super_master_id', $superId)->firstOrFail();
        $banca = Banca::where('code', 'BT001')->firstOrFail();
        $grupo = Grupo::where('code', 'GT001')->firstOrFail();
        $agencia = Agencia::where('code', 'LT001')->firstOrFail();
        $taquilla = Taquilla::where('code', 'TT001')->firstOrFail();
        $taquilla->update(['agencia_id' => $agencia->id, 'active' => true]);

        $this->asignar('super_master', $superId, 'master', (int) $master->id, 1_000);
        $this->asignar('master', (int) $master->id, 'banca', (int) $banca->id, 4_000);
        $this->asignar('banca', (int) $banca->id, 'grupo', (int) $grupo->id, 5_000);
        $this->asignar('grupo', (int) $grupo->id, 'agencia', (int) $agencia->id, 5_000);
        $this->asignar('agencia', (int) $agencia->id, 'taquilla', (int) $taquilla->id, 5_000);

        $juegoId = $this->juegoId();

        $apuesta = Apuesta::create([
            'taquilla_id' => $taquilla->id,
            'juego_id' => $juegoId,
            'combinacion' => ['animal' => 'Perro'],
            'amount_bs' => 1_000,
            'amount_usd' => 0,
            'exchange_rate_applied' => 36.50,
            'total_bs_equivalent' => 1_000,
            'estado' => 'vencido',
            'fecha_hora' => '2026-01-15 10:00:00',
            'sorteo_hora' => '2026-01-15 13:00:00',
        ]);

        // Premio ganado que nunca se pagó y terminó vencido.
        DetalleApuesta::create([
            'apuesta_id' => $apuesta->id,
            'combinacion' => ['animal' => 'Perro'],
            'monto' => 1_000,
            'premio_ganado' => 400,
            'premio_ganado_usd' => null,
        ]);

        $response = $this->actingAs($super, 'sanctum')->getJson(
            '/api/v1/participaciones/consulta?'
            .'tipo=super_master&id='.$superId
            .'&desde=2026-01-01&hasta=2026-01-31'
            .'&moneda=bs&juego_id='.$juegoId,
        );

        $response->assertOk()
            ->assertJsonPath('resumen.ventas', '1000.00')
            // Lo visible sigue siendo solo lo pagado; el vencido no se muestra.
            ->assertJsonPath('resumen.premios', '0.00')
            // La ganancia sí descuenta el premio total y deja el efectivo en
            // la agencia (1000 − 400).
            ->assertJsonPath('resumen.ganancia', '600.00');

        $this->assertArrayNotHasKey('premios_vencidos', $response->json('resumen'));
        $this->assertArrayNotHasKey('premios_totales', $response->json('resumen'));

        $filas = collect($response->json('distribucion'));

        $this->assertSame(540.0, (float) $filas->firstWhere('entidad.tipo', 'super_master')['monto']);
        $this->assertSame(3.0, (float) $filas->firstWhere('entidad.tipo', 'taquilla')['monto']);
    }

    public function test_el_premio_vencido_resta_aunque_la_agencia_no_tenga_participacion(): void
    {
        $super = $this->superUser();
        $agencia = Agencia::where('code', 'LT001')->firstOrFail();
        $taquilla = Taquilla::where('code', 'TT001')->firstOrFail();
        $taquilla->update(['agencia_id' => $agencia->id, 'active' => true]);

        $juegoId = $this->juegoId();

        $apuesta = Apuesta::create([
            'taquilla_id' => $taquilla->id,
            'juego_id' => $juegoId,
            'combinacion' => ['animal' => 'Perro'],
            'amount_bs' => 1_000,
            'amount_usd' => 0,
            'exchange_rate_applied' => 36.50,
            'total_bs_equivalent' => 1_000,
            'estado' => 'vencido',
            'fecha_hora' => '2026-01-15 10:00:00',
            'sorteo_hora' => '2026-01-15 13:00:00',
        ]);

        DetalleApuesta::create([
            'apuesta_id' => $apuesta->id,
            'combinacion' => ['animal' => 'Perro'],
            'monto' => 1_000,
            'premio_ganado' => 400,
            'premio_ganado_usd' => null,
        ]);

        // Sin filas de participación: la agencia retiene todo; el premio
        // vencido igual resta del cálculo.
        $response = $this->actingAs($super, 'sanctum')->getJson(
            '/api/v1/participaciones/consulta?'
            .'tipo=agencia&id='.$agencia->id
            .'&desde=2026-01-01&hasta=2026-01-31'
            .'&moneda=bs&juego_id='.$juegoId,
        );

        $response->assertOk()
            ->assertJsonPath('resumen.ventas', '1000.00')
            ->assertJsonPath('resumen.premios', '0.00')
            ->assertJsonPath('resumen.ganancia', '600.00')
            ->assertJsonPath('distribucion', []);
    }

    public function test_consulta_asignada_desde_banca_reparte_solo_su_tajada_del_total(): void
    {
        [$super, $banca] = $this->escenarioConGananciaSeiscientos();
        $juegoId = $this->juegoId();

        $response = $this->actingAs($super, 'sanctum')->getJson(
            '/api/v1/participaciones/consulta?'
            .'tipo=banca&id='.$banca->id
            .'&desde=2026-01-01&hasta=2026-01-31'
            .'&moneda=bs&juego_id='.$juegoId,
        );

        $response->assertOk()
            ->assertJsonPath('tipo_consulta', 'asignada')
            ->assertJsonPath('resumen.ganancia', '600.00');

        $filas = collect($response->json('distribucion'));

        $this->assertEqualsCanonicalizing(
            ['banca', 'grupo', 'agencia', 'taquilla'],
            $filas->pluck('entidad.tipo')->unique()->values()->all(),
        );
        $this->assertSame(24.0, (float) $filas->sum(fn (array $fila): float => (float) $fila['monto']));
        $this->assertSame(12.0, (float) $filas->firstWhere('entidad.tipo', 'banca')['monto']);
        $this->assertSame(3.0, (float) $filas->firstWhere('entidad.tipo', 'taquilla')['monto']);
    }

    public function test_consulta_generada_reparte_la_ganancia_del_subarbol(): void
    {
        [$super, $banca] = $this->escenarioConGananciaSeiscientos();
        $juegoId = $this->juegoId();

        $response = $this->actingAs($super, 'sanctum')->getJson(
            '/api/v1/participaciones/consulta-generada?'
            .'tipo=banca&id='.$banca->id
            .'&desde=2026-01-01&hasta=2026-01-31'
            .'&moneda=bs&juego_id='.$juegoId,
        );

        $response->assertOk()
            ->assertJsonPath('tipo_consulta', 'generada')
            ->assertJsonPath('resumen.ventas', '1000.00')
            ->assertJsonPath('resumen.ganancia', '600.00');

        $filas = collect($response->json('distribucion'));

        $this->assertSame(600.0, (float) $filas->sum(fn (array $fila): float => (float) $fila['monto']));
        $this->assertSame(300.0, (float) $filas->firstWhere('entidad.tipo', 'banca')['monto']);
        $this->assertSame(75.0, (float) $filas->firstWhere('entidad.tipo', 'taquilla')['monto']);
    }

    /**
     * Cadena sembrada con porcentajes relativos y una venta de enero por
     * 1.000 con premio devengado de 400: ganancia total y del subárbol = 600.
     *
     * @return array{0: User, 1: Banca}
     */
    private function escenarioConGananciaSeiscientos(): array
    {
        $super = $this->superUser();
        $superId = (int) $super->operador->entidad->id;
        $master = Master::where('super_master_id', $superId)->firstOrFail();
        $banca = Banca::where('code', 'BT001')->firstOrFail();
        $grupo = Grupo::where('code', 'GT001')->firstOrFail();
        $agencia = Agencia::where('code', 'LT001')->firstOrFail();
        $taquilla = Taquilla::where('code', 'TT001')->firstOrFail();
        $taquilla->update(['agencia_id' => $agencia->id, 'active' => true]);

        $this->asignar('super_master', $superId, 'master', (int) $master->id, 1_000);
        $this->asignar('master', (int) $master->id, 'banca', (int) $banca->id, 4_000);
        $this->asignar('banca', (int) $banca->id, 'grupo', (int) $grupo->id, 5_000);
        $this->asignar('grupo', (int) $grupo->id, 'agencia', (int) $agencia->id, 5_000);
        $this->asignar('agencia', (int) $agencia->id, 'taquilla', (int) $taquilla->id, 5_000);

        $apuesta = Apuesta::create([
            'taquilla_id' => $taquilla->id,
            'juego_id' => $this->juegoId(),
            'combinacion' => ['animal' => 'Perro'],
            'amount_bs' => 1_000,
            'amount_usd' => 0,
            'exchange_rate_applied' => 36.50,
            'total_bs_equivalent' => 1_000,
            'estado' => 'pendiente',
            'fecha_hora' => '2026-01-15 10:00:00',
            'sorteo_hora' => '2026-01-15 13:00:00',
        ]);

        DetalleApuesta::create([
            'apuesta_id' => $apuesta->id,
            'combinacion' => ['animal' => 'Perro'],
            'monto' => 1_000,
            'premio_ganado' => 400,
            'premio_ganado_usd' => null,
        ]);

        return [$super, $banca];
    }
}
