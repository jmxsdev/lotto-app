<?php

namespace Tests\Feature;

use App\Models\Agencia;
use App\Models\Apuesta;
use App\Models\Banca;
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
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Concerns\ConsultasDeBloqueo;
use Tests\TestCase;

/**
 * Probe de orden de bloqueos: el lock de mantenimiento debe preceder a
 * cualquier lectura de cadena dentro de la transacción de venta/anulación.
 *
 * La regla es de orden de sentencias —el lock puro de la banca va primero y
 * después se recalcula la cadena—, no de snapshot: vale igual bajo REPEATABLE
 * READ (MySQL) que bajo Read Committed (PostgreSQL), donde una lectura previa
 * no fija snapshot pero sí puede devolver la cadena vieja.
 */
final class R4MovimientoLockOrderTest extends TestCase
{
    use ConsultasDeBloqueo;
    use RefreshDatabase;

    private array $queries = [];

    private array $begins = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->queries = [];
        $this->begins = [];
        Event::listen(TransactionBeginning::class, function (): void {
            $this->begins[] = count($this->queries);
        });
        DB::listen(function ($q): void {
            $this->queries[] = strtolower($q->sql);
        });
    }

    private function user(): User
    {
        $u = User::where('email', 'super@lotto.com')->firstOrFail();
        $u->assignRole('super_master');

        return $u;
    }

    private function arbol(): array
    {
        $super = SuperMaster::firstOrFail();
        $m = Master::where('super_master_id', $super->id)->firstOrFail();
        $b = Banca::where('code', 'BT001')->firstOrFail();
        $b->update(['master_id' => $m->id]);
        $g = Grupo::where('code', 'GT001')->firstOrFail();
        $g->update(['banca_id' => $b->id]);
        $a = Agencia::where('code', 'LT001')->firstOrFail();
        $a->update(['grupo_id' => $g->id]);
        $t = Taquilla::where('code', 'TT001')->firstOrFail();
        $t->update(['grupo_id' => $g->id, 'agencia_id' => $a->id, 'active' => true]);
        $j = Juego::where('slug', 'lotto-activo')->firstOrFail();
        JuegoLimite::where('juego_id', $j->id)->delete();
        ExchangeRate::create(['rate' => 36.50, 'base_currency' => 'USD', 'reference_date' => now(), 'set_by' => $this->user()->id, 'is_active' => true]);

        return compact('super', 'm', 'b', 'g', 'a', 't', 'j');
    }

    private function venta(Taquilla $t, Juego $j): Apuesta
    {
        return app(ApuestaService::class)->createApuesta([
            'juego_id' => $j->id,
            'combinacion' => ['animal' => 'Delfín', 'numero' => 42],
            'amount_bs' => 10, 'amount_usd' => 0,
            'sorteo_hora' => now()->addDays(3)->toDateString().' 13:00:00',
        ], (int) $t->id, (int) $this->user()->id);
    }

    public function test_venta_toma_lock_de_banca_antes_de_leer_la_cadena(): void
    {
        $a = $this->arbol();
        $this->queries = [];
        $this->begins = [];

        $this->venta($a['t'], $a['j']);

        $this->assertNotEmpty($this->begins, 'La venta debe abrir una transacción.');
        $primera = $this->queries[$this->begins[0]] ?? '';

        // B1: la primera sentencia debe ser el lock PURO de la banca (sin
        // joins). Un join lee grupos/taquillas antes del lock y la venta
        // commitea a ancestros viejos aunque espere el lock.
        $this->assertStringStartsWith('select', $primera);
        $this->assertTrue($this->consultaLeeTabla($primera, 'bancas'), "El lock debe leer la banca; se leyó: {$primera}");
        $this->assertStringNotContainsString('join', $primera, "El lock de banca debe ser puro (sin joins); se leyó: {$primera}");
        $this->assertTrue($this->consultaTomaLockDeFila($primera), "El lock de banca debe ser de fila; se leyó: {$primera}");
    }

    public function test_anulacion_bloquea_banca_antes_de_apuesta(): void
    {
        $a = $this->arbol();
        $ap = $this->venta($a['t'], $a['j']);

        $this->queries = [];
        $this->begins = [];

        app(TicketAnulacionService::class)->anularApuestaSuelta($ap->fresh(), $this->user(), ['motivo' => 'probe']);

        $banca = null;
        $apuesta = null;
        foreach ($this->queries as $i => $sql) {
            if ($banca === null && $this->consultaLeeTabla($sql, 'bancas') && $this->consultaTomaLockDeFila($sql)) {
                $banca = $i;
            }
            if ($apuesta === null && $this->consultaLeeTabla($sql, 'apuestas') && $this->consultaTomaLockExclusivo($sql)) {
                $apuesta = $i;
            }
        }

        $this->assertNotNull($banca, 'La anulación debe tomar un lock de banca.');
        $this->assertNotNull($apuesta, 'La anulación debe bloquear la apuesta.');
        $this->assertStringNotContainsString('join', $this->queries[$banca], 'El lock de banca de la anulación debe ser puro (sin joins).');
        $this->assertLessThan($apuesta, $banca, 'La anulación debe bloquear la banca antes de bloquear la apuesta (el move hace banca -> apuestas).');
    }
}
