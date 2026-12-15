<?php

namespace Tests\Feature;

use App\Models\Agencia;
use App\Models\Apuesta;
use App\Models\Banca;
use App\Models\ConfiguracionEntidad;
use App\Models\ContadorVenta;
use App\Models\ExchangeRate;
use App\Models\Grupo;
use App\Models\Juego;
use App\Models\JuegoLimite;
use App\Models\Master;
use App\Models\SuperMaster;
use App\Models\Taquilla;
use App\Models\User;
use App\Services\ApuestaService;
use App\Services\TicketAnulacionService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class MovimientosConcurrenciaTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    private function user(): User
    {
        $u = User::where('email', 'super@lotto.com')->firstOrFail();
        $u->assignRole('super_master');

        return $u;
    }

    private function juego(): Juego
    {
        return Juego::where('slug', 'lotto-activo')->firstOrFail();
    }

    private function tasa(): void
    {
        ExchangeRate::create([
            'rate' => 36.50, 'base_currency' => 'USD', 'reference_date' => now(),
            'set_by' => $this->user()->id, 'is_active' => true,
        ]);
    }

    private function nodo(string $tipo, string $name, string $code, array $extra = []): mixed
    {
        $model = 'App\\Models\\'.ucfirst($tipo);

        return $model::create(array_merge([
            'name' => $name, 'code' => $code, 'active' => true, 'created_by' => $this->user()->id,
        ], $extra));
    }

    /**
 * Probes de concurrencia: venta/anulación serializadas contra movimientos de entidad.
 */
    private function arbol(): array
    {
        $super = SuperMaster::firstOrFail();
        $m1 = Master::where('super_master_id', $super->id)->firstOrFail();
        $m2 = $this->nodo('master', 'M2 probe', 'M2-PROBE', ['super_master_id' => $super->id]);
        $b1 = Banca::where('code', 'BT001')->firstOrFail();
        $b1->update(['master_id' => $m1->id, 'tiempo_eliminacion' => null]);
        $b2 = $this->nodo('banca', 'B2 probe', 'B2-PROBE', ['master_id' => $m2->id]);
        $g1 = Grupo::where('code', 'GT001')->firstOrFail();
        $g1->update(['banca_id' => $b1->id, 'tiempo_eliminacion' => null]);
        $g2 = $this->nodo('grupo', 'G2 probe', 'G2-PROBE', ['banca_id' => $b2->id]);
        $g3 = $this->nodo('grupo', 'G3 probe', 'G3-PROBE', ['banca_id' => $b1->id]);
        $a1 = Agencia::where('code', 'LT001')->firstOrFail();
        $a1->update(['grupo_id' => $g1->id]);
        $a2 = $this->nodo('agencia', 'A2 probe', 'A2-PROBE', ['grupo_id' => $g2->id]);
        $a3 = $this->nodo('agencia', 'A3 probe', 'A3-PROBE', ['grupo_id' => $g3->id]);
        $t1 = Taquilla::where('code', 'TT001')->firstOrFail();
        $t1->update(['grupo_id' => $g1->id, 'agencia_id' => $a1->id, 'active' => true]);
        $t2 = $this->nodo('taquilla', 'T2 probe', 'T2-PROBE', ['grupo_id' => $g2->id, 'agencia_id' => $a2->id]);
        $t3 = $this->nodo('taquilla', 'T3 probe', 'T3-PROBE', ['grupo_id' => $g3->id, 'agencia_id' => $a3->id]);

        return compact('super', 'm1', 'm2', 'b1', 'b2', 'g1', 'g2', 'g3', 'a1', 'a2', 'a3', 't1', 't2', 't3');
    }

    private function venta(Taquilla $t, Juego $j, float $bs, float $usd = 0): Apuesta
    {
        return app(ApuestaService::class)->createApuesta([
            'juego_id' => $j->id,
            'combinacion' => ['animal' => 'Delfín', 'numero' => 42],
            'amount_bs' => $bs, 'amount_usd' => $usd,
            'sorteo_hora' => now()->addDays(3)->toDateString().' 13:00:00',
        ], (int) $t->id, (int) $this->user()->id);
    }

    private function c(string $tipo, int $id, Juego $j, string $moneda = 'bs'): int
    {
        return (int) ContadorVenta::query()->where([
            'entidad_tipo' => $tipo, 'entidad_id' => $id, 'juego_id' => $j->id, 'moneda' => $moneda,
        ])->value('acumulado_centavos');
    }

    private function foto(array $tablas): string
    {
        $partes = [];
        foreach ($tablas as $t) {
            $partes[$t] = DB::table($t)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
        }

        return hash('sha256', serialize($partes));
    }

    public function test_probe_move_recomputa_ancestros_compartidos_y_mixto(): void
    {
        $a = $this->arbol();
        $j = $this->juego();
        $this->tasa();
        JuegoLimite::where('juego_id', $j->id)->delete();

        $this->venta($a['t1'], $j, 10, 2);
        $this->venta($a['t3'], $j, 4);
        $this->venta($a['t2'], $j, 7, 1);

        $this->assertSame(1400, $this->c('banca', (int) $a['b1']->id, $j));
        $this->assertSame(200, $this->c('banca', (int) $a['b1']->id, $j, 'usd'));
        $this->assertSame(2100, $this->c('super_master', (int) $a['super']->id, $j));
        $this->assertSame(300, $this->c('super_master', (int) $a['super']->id, $j, 'usd'));

        $this->actingAs($this->user(), 'sanctum')
            ->putJson('/api/v1/grupos/'.$a['g1']->id, [
                'banca_id' => $a['b2']->id, 'reason_code' => 'business_decision',
            ])->assertStatus(200);

        $this->assertSame(1000, $this->c('grupo', (int) $a['g1']->id, $j));
        $this->assertSame(200, $this->c('grupo', (int) $a['g1']->id, $j, 'usd'));
        $this->assertSame(1000, $this->c('taquilla', (int) $a['t1']->id, $j));
        $this->assertSame(200, $this->c('taquilla', (int) $a['t1']->id, $j, 'usd'));
        // Hermano que no se mueve sigue en la banca vieja.
        $this->assertSame(400, $this->c('banca', (int) $a['b1']->id, $j));
        $this->assertSame(0, $this->c('banca', (int) $a['b1']->id, $j, 'usd'));
        $this->assertSame(400, $this->c('master', (int) $a['m1']->id, $j));
        $this->assertSame(0, $this->c('master', (int) $a['m1']->id, $j, 'usd'));
        // Destino: ventas previas + subárbol movido, sin doble conteo.
        $this->assertSame(1700, $this->c('banca', (int) $a['b2']->id, $j));
        $this->assertSame(300, $this->c('banca', (int) $a['b2']->id, $j, 'usd'));
        $this->assertSame(1700, $this->c('master', (int) $a['m2']->id, $j));
        $this->assertSame(300, $this->c('master', (int) $a['m2']->id, $j, 'usd'));
        // Ancestro compartido: total global una sola vez.
        $this->assertSame(2100, $this->c('super_master', (int) $a['super']->id, $j));
        $this->assertSame(300, $this->c('super_master', (int) $a['super']->id, $j, 'usd'));
    }

    public function test_probe_422_mensaje_exacto_y_sin_mutaciones(): void
    {
        $a = $this->arbol();
        $j = $this->juego();
        $this->tasa();
        JuegoLimite::where('juego_id', $j->id)->delete();
        $this->venta($a['t1'], $j, 10);
        JuegoLimite::updateOrCreate([
            'juego_id' => $j->id, 'entidad_tipo' => 'banca', 'entidad_id' => $a['b2']->id, 'moneda' => 'bs',
        ], ['limite_maximo' => 5]);

        $antes = $this->foto(['bancas', 'grupos', 'agencias', 'taquillas', 'contadores_ventas', 'juego_limites', 'configuraciones_entidad']);
        $r = $this->actingAs($this->user(), 'sanctum')
            ->putJson('/api/v1/grupos/'.$a['g1']->id, [
                'banca_id' => $a['b2']->id, 'reason_code' => 'business_decision',
            ]);
        $r->assertStatus(422);
        $msg = (string) $r->json('message');
        $esperado = sprintf(
            'No se puede mover el grupo %s (id %d) a la banca %s (id %d): las ventas acumuladas del juego Lotto Activo en BS (10) superan el límite de la banca destino (5).',
            $a['g1']->name, $a['g1']->id, $a['b2']->name, $a['b2']->id,
        );
        fwrite(STDERR, "\nPROBE_MSG={$msg}\n");
        $this->assertSame($esperado, $msg);
        $this->assertSame((int) $a['b1']->id, (int) $a['g1']->fresh()->banca_id);
        $this->assertSame($antes, $this->foto(['bancas', 'grupos', 'agencias', 'taquillas', 'contadores_ventas', 'juego_limites', 'configuraciones_entidad']), 'Un rechazo no debe mutar datos.');
    }

    public function test_probe_anulacion_despues_del_move_decrementa_cadena_actual(): void
    {
        $a = $this->arbol();
        $j = $this->juego();
        $this->tasa();
        JuegoLimite::where('juego_id', $j->id)->delete();
        $ap = $this->venta($a['t1'], $j, 10);

        $this->actingAs($this->user(), 'sanctum')
            ->putJson('/api/v1/grupos/'.$a['g1']->id, [
                'banca_id' => $a['b2']->id, 'reason_code' => 'business_decision',
            ])->assertStatus(200);
        $this->assertSame(1000, $this->c('banca', (int) $a['b2']->id, $j));
        $this->assertSame(0, $this->c('banca', (int) $a['b1']->id, $j));

        app(TicketAnulacionService::class)->anularApuestaSuelta($ap->fresh(), $this->user(), ['motivo' => 'probe']);

        $this->assertSame(0, $this->c('banca', (int) $a['b2']->id, $j));
        $this->assertSame(0, $this->c('master', (int) $a['m2']->id, $j));
        $this->assertSame(0, $this->c('grupo', (int) $a['g1']->id, $j));
        $this->assertSame(0, $this->c('taquilla', (int) $a['t1']->id, $j));
        $this->assertSame(0, $this->c('super_master', (int) $a['super']->id, $j));
        // La cadena vieja no se toca (ya estaba en 0; piso defensivo).
        $this->assertSame(0, $this->c('banca', (int) $a['b1']->id, $j));
        $this->assertSame(0, $this->c('master', (int) $a['m1']->id, $j));
    }

    public function test_probe_limite_en_ancestro_master_nuevo_tambien_rechaza(): void
    {
        $a = $this->arbol();
        $j = $this->juego();
        $this->tasa();
        JuegoLimite::where('juego_id', $j->id)->delete();
        $this->venta($a['t1'], $j, 10);
        // La banca destino no tiene máximo; el master nuevo sí (5 < 10).
        JuegoLimite::updateOrCreate([
            'juego_id' => $j->id, 'entidad_tipo' => 'master', 'entidad_id' => $a['m2']->id, 'moneda' => 'bs',
        ], ['limite_maximo' => 5]);

        $antes = $this->foto(['grupos', 'contadores_ventas', 'juego_limites']);
        $r = $this->actingAs($this->user(), 'sanctum')
            ->putJson('/api/v1/grupos/'.$a['g1']->id, [
                'banca_id' => $a['b2']->id, 'reason_code' => 'business_decision',
            ]);
        $r->assertStatus(422);
        $this->assertStringContainsString('master', (string) $r->json('message'));
        $this->assertSame((int) $a['b1']->id, (int) $a['g1']->fresh()->banca_id);
        $this->assertSame($antes, $this->foto(['grupos', 'contadores_ventas', 'juego_limites']));
    }

    public function test_probe_config_contra_ancestro_no_padre_directo(): void
    {
        $a = $this->arbol();
        $j = $this->juego();
        $this->tasa();
        JuegoLimite::where('juego_id', $j->id)->delete();
        // Banca destino sin override; master nuevo 5; grupo 30 debe rechazarse.
        $a['g1']->update(['tiempo_eliminacion' => 30]);
        $a['b2']->update(['tiempo_eliminacion' => null]);
        ConfiguracionEntidad::create([
            'entidad_tipo' => 'master', 'entidad_id' => $a['m2']->id,
            'clave' => 'tiempo_eliminacion', 'valor' => 5,
            'created_by' => $this->user()->id, 'updated_by' => $this->user()->id,
        ]);

        $antes = $this->foto(['grupos', 'bancas', 'masters', 'contadores_ventas', 'configuraciones_entidad']);
        $r = $this->actingAs($this->user(), 'sanctum')
            ->putJson('/api/v1/grupos/'.$a['g1']->id, [
                'banca_id' => $a['b2']->id, 'reason_code' => 'business_decision',
            ]);
        $r->assertStatus(422)->assertJsonValidationErrors('tiempo_eliminacion');
        $this->assertSame((int) $a['b1']->id, (int) $a['g1']->fresh()->banca_id);
        $this->assertSame(30, (int) $a['g1']->fresh()->tiempo_eliminacion);
        $this->assertSame($antes, $this->foto(['grupos', 'bancas', 'masters', 'contadores_ventas', 'configuraciones_entidad']));
    }
}
