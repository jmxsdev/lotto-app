<?php

namespace Tests\Feature;

use App\Models\Apuesta;
use App\Models\AuditEvent;
use App\Models\Banca;
use App\Models\CierreCaja;
use App\Models\ExchangeRate;
use App\Models\Grupo;
use App\Models\Juego;
use App\Models\Master;
use App\Models\Taquilla;
use App\Models\User;
use Carbon\Carbon;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use RuntimeException;
use Tests\TestCase;

/**
 * Cierre automático diario de caja.
 *
 * Una fila por taquilla activa y día calendario ya terminado, idempotente y
 * con recuperación: los días pendientes se procesan en orden ascendente y la
 * cadena de una taquilla se detiene en el primer día que falla.
 */
class CierreAutomaticoTest extends TestCase
{
    use RefreshDatabase;

    private static bool $failAudit = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        Carbon::setTestNow(Carbon::create(2026, 8, 12, 0, 5, 0));

        AuditEvent::creating(static function (): void {
            if (self::$failAudit) {
                throw new RuntimeException('forced audit insert failure');
            }
        });
    }

    protected function tearDown(): void
    {
        self::$failAudit = false;
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function superUser(): User
    {
        return User::where('email', 'super@lotto.com')->firstOrFail();
    }

    private function grupoSeeded(): Grupo
    {
        return Grupo::where('code', 'GT001')->firstOrFail();
    }

    /**
     * Taquilla activa creada hace varios días (elegible para cerrar ayer).
     */
    private function crearTaquilla(string $code, array $atributos = [], ?Grupo $grupo = null): Taquilla
    {
        $taquilla = Taquilla::create([
            'name' => 'Taquilla '.$code,
            'code' => $code,
            'grupo_id' => ($grupo ?? $this->grupoSeeded())->id,
            'activation_code' => $code.'-CODE',
            'active' => true,
            'created_by' => $this->superUser()->id,
        ]);

        $taquilla->forceFill(['created_at' => Carbon::create(2026, 8, 1, 9, 0, 0)])->save();

        if ($atributos !== []) {
            $taquilla->forceFill($atributos)->save();
        }

        return $taquilla->refresh();
    }

    /**
     * Grupo con banca propia, aislado del árbol sembrado para poder desactivar
     * la cadena de una taquilla sin afectar a las demás.
     */
    private function crearGrupo(string $code, array $atributos = []): Grupo
    {
        $banca = Banca::create([
            'name' => 'Banca '.$code,
            'code' => 'B'.$code,
            'active' => true,
            'master_id' => Master::factory()->create()->id,
            'created_by' => $this->superUser()->id,
        ]);

        return Grupo::create(array_merge([
            'name' => 'Grupo '.$code,
            'code' => $code,
            'banca_id' => $banca->id,
            'active' => true,
            'created_by' => $this->superUser()->id,
        ], $atributos));
    }

    private function crearApuesta(Taquilla $taquilla, array $overrides = []): Apuesta
    {
        $juego = Juego::where('slug', 'lotto-activo')->firstOrFail();

        return Apuesta::create(array_merge([
            'taquilla_id' => $taquilla->id,
            'juego_id' => $juego->id,
            'combinacion' => json_encode(['animal' => 'Perro']),
            'amount_bs' => 0,
            'amount_usd' => 0,
            'exchange_rate_applied' => 36.50,
            'total_bs_equivalent' => 0,
            'estado' => 'pendiente',
            'fecha_hora' => now(),
            'sorteo_hora' => now()->addHour(),
        ], $overrides));
    }

    private function crearCierre(Taquilla $taquilla, array $overrides = []): CierreCaja
    {
        return CierreCaja::create(array_merge([
            'taquilla_id' => $taquilla->id,
            'fecha_inicio' => Carbon::create(2026, 8, 11, 8, 0, 0),
            'fecha_fin' => Carbon::create(2026, 8, 11, 14, 0, 0),
            'total_ventas_bs' => 100,
            'total_ventas_usd' => 0,
            'total_ventas_bs_equivalent' => 100,
            'total_egresos_bs' => 0,
            'total_egresos_usd' => 0,
            'total_efectivo_bs' => 100,
            'total_efectivo_usd' => 0,
            'exchange_rate_cierre' => 36.50,
            'created_by' => $this->superUser()->id,
            'origen' => CierreCaja::ORIGEN_MANUAL,
        ], $overrides));
    }

    private function crearTasa(): ExchangeRate
    {
        return ExchangeRate::create([
            'rate' => 36.50,
            'base_currency' => 'USD',
            'reference_date' => now(),
            'set_by' => $this->superUser()->id,
            'notes' => 'Tasa de prueba',
            'is_active' => true,
        ]);
    }

    /**
     * @return Collection<int, CierreCaja>
     */
    private function filasAutomaticas(Taquilla $taquilla)
    {
        return CierreCaja::where('taquilla_id', $taquilla->id)
            ->where('origen', CierreCaja::ORIGEN_AUTOMATICO)
            ->orderBy('dia_cierre')
            ->get();
    }

    // ==================================================
    // Fila automática del día
    // ==================================================

    public function test_taquilla_activa_sin_movimientos_crea_fila_en_ceros_con_actor_de_sistema(): void
    {
        $taquilla = $this->crearTaquilla('TCA01');

        $this->artisan('cierre:automatico')->assertExitCode(0);

        $filas = $this->filasAutomaticas($taquilla);

        $this->assertCount(1, $filas);

        $fila = $filas->first();

        $this->assertSame('2026-08-11', $fila->dia_cierre->format('Y-m-d'));
        $this->assertNull($fila->created_by);
        $this->assertSame(CierreCaja::ORIGEN_AUTOMATICO, $fila->origen);
        $this->assertEquals(0.0, (float) $fila->total_ventas_bs);
        $this->assertEquals(0.0, (float) $fila->total_efectivo_bs);
        $this->assertNull($fila->arqueo_efectivo_bs);
        $this->assertSame('2026-08-11 23:59:59', $fila->fecha_fin->format('Y-m-d H:i:s'));

        $evento = AuditEvent::where('action', 'cierre.created')->latest('id')->firstOrFail();

        $this->assertSame('system', $evento->actor_type);
        $this->assertNull($evento->actor_id);
        $this->assertSame((int) $taquilla->id, (int) $evento->taquilla_id);
        $this->assertSame(CierreCaja::ORIGEN_AUTOMATICO, $evento->context['origen']);
        $this->assertSame('2026-08-11', $evento->context['dia_cierre']);
        $this->assertNull($evento->after['created_by']);
    }

    public function test_periodo_cubre_la_cola_del_dia_desde_el_ultimo_cierre_manual(): void
    {
        $taquilla = $this->crearTaquilla('TCA02');
        $this->crearCierre($taquilla, [
            'fecha_inicio' => Carbon::create(2026, 8, 11, 8, 0, 0),
            'fecha_fin' => Carbon::create(2026, 8, 11, 14, 0, 0),
        ]);
        $this->crearApuesta($taquilla, [
            'amount_bs' => 50,
            'total_bs_equivalent' => 50,
            'fecha_hora' => Carbon::create(2026, 8, 11, 18, 0, 0),
        ]);

        $this->artisan('cierre:automatico')->assertExitCode(0);

        $fila = $this->filasAutomaticas($taquilla)->firstOrFail();

        $this->assertSame('2026-08-11 14:00:00', $fila->fecha_inicio->format('Y-m-d H:i:s'));
        $this->assertSame('2026-08-11 23:59:59', $fila->fecha_fin->format('Y-m-d H:i:s'));
        $this->assertEquals(50.0, (float) $fila->total_ventas_bs);
    }

    public function test_re_corrida_no_duplica_la_fila_del_dia(): void
    {
        $taquilla = $this->crearTaquilla('TCA03');

        $this->artisan('cierre:automatico')->assertExitCode(0);
        $this->artisan('cierre:automatico')->assertExitCode(0);

        $this->assertCount(1, $this->filasAutomaticas($taquilla));
    }

    public function test_el_dia_en_curso_no_se_cierra(): void
    {
        $taquilla = $this->crearTaquilla('TCA04');

        $this->artisan('cierre:automatico')->assertExitCode(0);

        $this->assertSame(0, CierreCaja::where('taquilla_id', $taquilla->id)
            ->whereDate('dia_cierre', '2026-08-12')
            ->count());
    }

    // ==================================================
    // Recuperación de días pendientes
    // ==================================================

    public function test_recuperacion_crea_los_dias_pendientes_encadenados(): void
    {
        $taquilla = $this->crearTaquilla('TCA05');
        $this->crearCierre($taquilla, [
            'origen' => CierreCaja::ORIGEN_AUTOMATICO,
            'created_by' => null,
            'dia_cierre' => '2026-08-08',
            'fecha_inicio' => Carbon::create(2026, 8, 8, 8, 0, 0),
            'fecha_fin' => Carbon::create(2026, 8, 8, 23, 59, 59),
        ]);

        $this->artisan('cierre:automatico')->assertExitCode(0);

        $filas = $this->filasAutomaticas($taquilla);

        $this->assertCount(4, $filas);
        $this->assertSame(
            ['2026-08-08', '2026-08-09', '2026-08-10', '2026-08-11'],
            $filas->map(fn (CierreCaja $fila): string => $fila->dia_cierre->format('Y-m-d'))->all(),
        );

        $nuevas = $filas->slice(1)->values();

        $this->assertSame(
            $filas[0]->fecha_fin->format('Y-m-d H:i:s'),
            $nuevas[0]->fecha_inicio->format('Y-m-d H:i:s'),
        );
        $this->assertSame(
            $nuevas[0]->fecha_fin->format('Y-m-d H:i:s'),
            $nuevas[1]->fecha_inicio->format('Y-m-d H:i:s'),
        );
        $this->assertSame(
            $nuevas[1]->fecha_fin->format('Y-m-d H:i:s'),
            $nuevas[2]->fecha_inicio->format('Y-m-d H:i:s'),
        );
    }

    public function test_dia_fallido_detiene_la_cadena_de_la_taquilla_y_la_re_corrida_lo_crea(): void
    {
        $taquilla = $this->crearTaquilla('TCA06');
        $this->crearCierre($taquilla, [
            'origen' => CierreCaja::ORIGEN_AUTOMATICO,
            'created_by' => null,
            'dia_cierre' => '2026-08-08',
            'fecha_inicio' => Carbon::create(2026, 8, 8, 8, 0, 0),
            'fecha_fin' => Carbon::create(2026, 8, 8, 23, 59, 59),
        ]);

        ExchangeRate::query()->delete();

        $this->artisan('cierre:automatico')->assertExitCode(1);

        $this->assertCount(1, $this->filasAutomaticas($taquilla));

        $this->crearTasa();

        $this->artisan('cierre:automatico')->assertExitCode(0);

        $this->assertCount(4, $this->filasAutomaticas($taquilla));
    }

    public function test_auditoria_caida_no_crea_la_fila_y_la_re_corrida_la_crea(): void
    {
        $taquilla = $this->crearTaquilla('TCA07');

        self::$failAudit = true;

        $this->artisan('cierre:automatico')->assertExitCode(1);

        self::$failAudit = false;

        $this->assertCount(0, $this->filasAutomaticas($taquilla));

        $this->artisan('cierre:automatico')->assertExitCode(0);

        $this->assertCount(1, $this->filasAutomaticas($taquilla));
    }

    public function test_dia_sellado_por_un_cierre_posterior_se_omite_sin_crear_fila(): void
    {
        $taquilla = $this->crearTaquilla('TCA08');
        $this->crearCierre($taquilla, [
            'origen' => CierreCaja::ORIGEN_AUTOMATICO,
            'created_by' => null,
            'dia_cierre' => '2026-08-09',
            'fecha_inicio' => Carbon::create(2026, 8, 9, 8, 0, 0),
            'fecha_fin' => Carbon::create(2026, 8, 9, 23, 59, 59),
        ]);

        // Cierre manual posterior creado durante la caída del scheduler.
        $this->crearCierre($taquilla, [
            'fecha_inicio' => Carbon::create(2026, 8, 10, 8, 0, 0),
            'fecha_fin' => Carbon::create(2026, 8, 11, 14, 0, 0),
        ]);

        $codigoSalida = Artisan::call('cierre:automatico');
        $salida = Artisan::output();

        $filas = $this->filasAutomaticas($taquilla);

        $this->assertSame(0, $codigoSalida);
        $this->assertCount(2, $filas);
        $this->assertSame(
            ['2026-08-09', '2026-08-11'],
            $filas->map(fn (CierreCaja $fila): string => $fila->dia_cierre->format('Y-m-d'))->all(),
        );
        $this->assertStringContainsString('sellada', $salida);
        $this->assertStringContainsString('omitidos: 1', $salida);
    }

    // ==================================================
    // Elegibilidad de la taquilla
    // ==================================================

    public function test_taquilla_inactiva_eliminada_o_con_marca_de_ancestro_no_crea(): void
    {
        $inactiva = $this->crearTaquilla('TCA09', ['active' => false]);
        $eliminada = $this->crearTaquilla('TCA10');
        $marcada = $this->crearTaquilla('TCA11', [
            'desactivado_por_tipo' => 'grupo',
            'desactivado_por_id' => $this->grupoSeeded()->id,
        ]);

        $eliminada->delete();

        $this->artisan('cierre:automatico')->assertExitCode(0);

        $this->assertSame(0, CierreCaja::whereIn('taquilla_id', [$inactiva->id, $eliminada->id, $marcada->id])->count());
    }

    public function test_taquilla_creada_hoy_no_crea_fila_de_ayer(): void
    {
        $taquilla = Taquilla::create([
            'name' => 'Taquilla nueva',
            'code' => 'TCA12',
            'grupo_id' => $this->grupoSeeded()->id,
            'activation_code' => 'TCA12-CODE',
            'active' => true,
            'created_by' => $this->superUser()->id,
        ]);

        $this->artisan('cierre:automatico')->assertExitCode(0);

        $this->assertSame(0, CierreCaja::where('taquilla_id', $taquilla->id)->count());
    }

    public function test_taquilla_con_active_propio_y_cadena_inactiva_no_crea_fila_automatica(): void
    {
        $grupoInactivo = $this->crearGrupo('TCAG01', ['active' => false]);
        $conGrupoInactivo = $this->crearTaquilla('TCA18', [], $grupoInactivo);

        $grupoConBancaInactiva = $this->crearGrupo('TCAG02');
        $grupoConBancaInactiva->banca->forceFill(['active' => false])->save();
        $conBancaInactiva = $this->crearTaquilla('TCA19', [], $grupoConBancaInactiva);

        $this->assertTrue($conGrupoInactivo->active);
        $this->assertTrue($conBancaInactiva->active);

        $this->artisan('cierre:automatico')->assertExitCode(0);

        $this->assertSame(0, CierreCaja::whereIn('taquilla_id', [$conGrupoInactivo->id, $conBancaInactiva->id])->count());
    }

    public function test_taquilla_con_cadena_activa_crea_la_fila_automatica(): void
    {
        $grupo = $this->crearGrupo('TCAG03');
        $taquilla = $this->crearTaquilla('TCA20', [], $grupo);

        $this->artisan('cierre:automatico')->assertExitCode(0);

        $filas = $this->filasAutomaticas($taquilla);

        $this->assertCount(1, $filas);
        $this->assertSame('2026-08-11', $filas->first()->dia_cierre->format('Y-m-d'));
    }

    public function test_al_reactivar_la_cadena_se_recuperan_los_dias_pendientes(): void
    {
        $grupo = $this->crearGrupo('TCAG04');
        $taquilla = $this->crearTaquilla('TCA21', [], $grupo);
        $this->crearCierre($taquilla, [
            'origen' => CierreCaja::ORIGEN_AUTOMATICO,
            'created_by' => null,
            'dia_cierre' => '2026-08-08',
            'fecha_inicio' => Carbon::create(2026, 8, 8, 8, 0, 0),
            'fecha_fin' => Carbon::create(2026, 8, 8, 23, 59, 59),
        ]);

        $grupo->forceFill(['active' => false])->save();

        $this->artisan('cierre:automatico')->assertExitCode(0);

        $this->assertCount(1, $this->filasAutomaticas($taquilla));

        $grupo->forceFill(['active' => true])->save();

        $this->artisan('cierre:automatico')->assertExitCode(0);

        $filas = $this->filasAutomaticas($taquilla);

        $this->assertCount(4, $filas);
        $this->assertSame(
            ['2026-08-08', '2026-08-09', '2026-08-10', '2026-08-11'],
            $filas->map(fn (CierreCaja $fila): string => $fila->dia_cierre->format('Y-m-d'))->all(),
        );
    }

    // ==================================================
    // Opción --day
    // ==================================================

    public function test_opcion_day_de_un_dia_pasado_crea_solo_ese_dia(): void
    {
        $taquilla = $this->crearTaquilla('TCA13');
        $this->crearCierre($taquilla, [
            'origen' => CierreCaja::ORIGEN_AUTOMATICO,
            'created_by' => null,
            'dia_cierre' => '2026-08-08',
            'fecha_inicio' => Carbon::create(2026, 8, 8, 8, 0, 0),
            'fecha_fin' => Carbon::create(2026, 8, 8, 23, 59, 59),
        ]);

        $this->artisan('cierre:automatico', ['--day' => '2026-08-10'])->assertExitCode(0);

        $filas = $this->filasAutomaticas($taquilla);

        $this->assertCount(2, $filas);
        $this->assertSame(
            ['2026-08-08', '2026-08-10'],
            $filas->map(fn (CierreCaja $fila): string => $fila->dia_cierre->format('Y-m-d'))->all(),
        );
    }

    public function test_opcion_day_del_dia_en_curso_falla_sin_crear(): void
    {
        $taquilla = $this->crearTaquilla('TCA14');

        $this->artisan('cierre:automatico', ['--day' => '2026-08-12'])->assertExitCode(1);

        $this->assertSame(0, CierreCaja::where('taquilla_id', $taquilla->id)->count());
    }

    public function test_opcion_day_de_un_dia_futuro_falla_sin_crear(): void
    {
        $taquilla = $this->crearTaquilla('TCA15');

        $this->artisan('cierre:automatico', ['--day' => '2026-08-20'])->assertExitCode(1);

        $this->assertSame(0, CierreCaja::where('taquilla_id', $taquilla->id)->count());
    }

    public function test_opcion_day_invalida_falla_sin_crear(): void
    {
        $taquilla = $this->crearTaquilla('TCA16');

        $this->artisan('cierre:automatico', ['--day' => 'ayer'])->assertExitCode(1);

        $this->assertSame(0, CierreCaja::where('taquilla_id', $taquilla->id)->count());
    }

    // ==================================================
    // Salida y agenda
    // ==================================================

    public function test_la_salida_imprime_los_conteos_del_resumen(): void
    {
        $this->crearTaquilla('TCA17');

        $this->artisan('cierre:automatico')
            ->expectsOutputToContain('creados: 1')
            ->expectsOutputToContain('omitidos: 0')
            ->expectsOutputToContain('fallidos: 0')
            ->assertExitCode(0);
    }

    public function test_la_agenda_incluye_el_cierre_automatico_a_medianoche(): void
    {
        $this->artisan('schedule:list')
            ->expectsOutputToContain('cierre:automatico');
    }
}
