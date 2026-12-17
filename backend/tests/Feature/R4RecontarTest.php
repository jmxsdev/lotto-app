<?php

namespace Tests\Feature;

use App\Models\Agencia;
use App\Models\Apuesta;
use App\Models\Banca;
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
use App\Services\RecontadorContadoresService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Lotto\Kernel\Participaciones\Domain\EntidadRef;
use Tests\TestCase;

/**
 * R4 — recuento de contadores desde apuestas no anuladas (S9).
 *
 * Cubre el comando de reparación completa `contadores:recontar` (idempotente)
 * y el recuento scoped que usa el movimiento de entidades.
 */
final class R4RecontarTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    private function superUser(): User
    {
        $user = User::where('email', 'super@lotto.com')->firstOrFail();
        $user->assignRole('super_master');

        return $user;
    }

    private function juego(): Juego
    {
        return Juego::where('slug', 'lotto-activo')->firstOrFail();
    }

    private function tasa(): void
    {
        ExchangeRate::create([
            'rate' => 36.50,
            'base_currency' => 'USD',
            'reference_date' => now(),
            'set_by' => $this->superUser()->id,
            'is_active' => true,
        ]);
    }

    /**
     * @return array{super: SuperMaster, master: Master, banca: Banca, grupo: Grupo, agencia: Agencia, taquilla: Taquilla}
     */
    private function arbol(): array
    {
        $super = SuperMaster::firstOrFail();
        $master = Master::query()->where('super_master_id', $super->id)->firstOrFail();
        $banca = Banca::where('code', 'BT001')->firstOrFail();
        $banca->update(['master_id' => $master->id]);
        $grupo = Grupo::where('code', 'GT001')->firstOrFail();
        $grupo->update(['banca_id' => $banca->id]);
        $agencia = Agencia::where('code', 'LT001')->firstOrFail();
        $agencia->update(['grupo_id' => $grupo->id]);
        $taquilla = Taquilla::where('code', 'TT001')->firstOrFail();
        $taquilla->update([
            'grupo_id' => $grupo->id,
            'agencia_id' => $agencia->id,
            'active' => true,
        ]);

        return compact('super', 'master', 'banca', 'grupo', 'agencia', 'taquilla');
    }

    private function venta(Taquilla $taquilla, Juego $juego, float $bs, float $usd = 0): Apuesta
    {
        return app(ApuestaService::class)->createApuesta([
            'juego_id' => $juego->id,
            'combinacion' => ['animal' => 'Delfín', 'numero' => 42],
            'amount_bs' => $bs,
            'amount_usd' => $usd,
            'sorteo_hora' => now()->addDays(3)->toDateString().' 13:00:00',
        ], (int) $taquilla->id, (int) $this->superUser()->id);
    }

    private function contador(string $tipo, int $entidadId, Juego $juego, string $moneda = 'bs'): int
    {
        return (int) ContadorVenta::query()
            ->where('entidad_tipo', $tipo)
            ->where('entidad_id', $entidadId)
            ->where('juego_id', $juego->id)
            ->where('moneda', $moneda)
            ->value('acumulado_centavos');
    }

    /**
     * @return array<int, array{entidad_tipo: string, entidad_id: int, juego_id: int, moneda: string, acumulado_centavos: int}>
     */
    private function fotografia(): array
    {
        return ContadorVenta::query()
            ->orderBy('entidad_tipo')
            ->orderBy('entidad_id')
            ->orderBy('juego_id')
            ->orderBy('moneda')
            ->get()
            ->map(fn (ContadorVenta $fila): array => [
                'entidad_tipo' => (string) $fila->entidad_tipo,
                'entidad_id' => (int) $fila->entidad_id,
                'juego_id' => (int) $fila->juego_id,
                'moneda' => (string) $fila->moneda,
                'acumulado_centavos' => (int) $fila->acumulado_centavos,
            ])
            ->all();
    }

    public function test_comando_reconstruye_contadores_desde_ventas_no_anuladas_e_ignora_anuladas(): void
    {
        $arbol = $this->arbol();
        $juego = $this->juego();
        $this->tasa();
        JuegoLimite::where('juego_id', $juego->id)->delete();

        // Dos ventas vivas (10 BS y 20 BS) y una anulada (100 BS).
        $this->venta($arbol['taquilla'], $juego, 10);
        $this->venta($arbol['taquilla'], $juego, 20);
        $anulada = $this->venta($arbol['taquilla'], $juego, 100);
        $anulada->update(['estado' => 'anulada']);

        // Corrupción deliberada: valores inflados y una fila borrada.
        ContadorVenta::query()->update(['acumulado_centavos' => 999_999]);
        ContadorVenta::query()
            ->where('entidad_tipo', 'taquilla')
            ->where('entidad_id', $arbol['taquilla']->id)
            ->delete();

        $this->artisan('contadores:recontar')->assertExitCode(0);

        $niveles = [
            ['super_master', (int) $arbol['super']->id],
            ['master', (int) $arbol['master']->id],
            ['banca', (int) $arbol['banca']->id],
            ['grupo', (int) $arbol['grupo']->id],
            ['agencia', (int) $arbol['agencia']->id],
            ['taquilla', (int) $arbol['taquilla']->id],
        ];

        foreach ($niveles as [$tipo, $id]) {
            $this->assertSame(3_000, $this->contador($tipo, $id, $juego), "Nivel {$tipo} debe reconstruirse.");
        }
    }

    public function test_comando_es_idempotente(): void
    {
        $arbol = $this->arbol();
        $juego = $this->juego();
        $this->tasa();
        JuegoLimite::where('juego_id', $juego->id)->delete();

        // Ventas mixtas BS/USD.
        $this->venta($arbol['taquilla'], $juego, 10, 2);

        $this->artisan('contadores:recontar')->assertExitCode(0);
        $primera = $this->fotografia();

        $this->artisan('contadores:recontar')->assertExitCode(0);
        $segunda = $this->fotografia();

        $this->assertSame($primera, $segunda);
        $this->assertSame(1_000, $this->contador('banca', (int) $arbol['banca']->id, $juego, 'bs'));
        $this->assertSame(200, $this->contador('banca', (int) $arbol['banca']->id, $juego, 'usd'));
    }

    public function test_comando_pone_en_cero_contadores_sin_ventas_vivas(): void
    {
        $arbol = $this->arbol();
        $juego = $this->juego();
        $this->tasa();
        JuegoLimite::where('juego_id', $juego->id)->delete();

        $apuesta = $this->venta($arbol['taquilla'], $juego, 10);
        $apuesta->update(['estado' => 'anulada']);

        $this->artisan('contadores:recontar')->assertExitCode(0);

        $this->assertSame(0, $this->contador('banca', (int) $arbol['banca']->id, $juego));
        $this->assertSame(0, $this->contador('taquilla', (int) $arbol['taquilla']->id, $juego));
    }

    public function test_recontar_scoped_solo_toca_las_entidades_indicadas(): void
    {
        $arbol = $this->arbol();
        $juego = $this->juego();
        $this->tasa();
        JuegoLimite::where('juego_id', $juego->id)->delete();

        $this->venta($arbol['taquilla'], $juego, 10);

        // Otra rama con contador manipulado: el recuento scoped no la toca.
        $otraBanca = Banca::create([
            'master_id' => $this->masterAjenoId(),
            'name' => 'Banca Intacta',
            'code' => 'BT-INT',
            'active' => true,
            'created_by' => $this->superUser()->id,
        ]);
        ContadorVenta::create([
            'entidad_tipo' => 'banca',
            'entidad_id' => $otraBanca->id,
            'juego_id' => $juego->id,
            'moneda' => 'bs',
            'acumulado_centavos' => 777,
        ]);

        // Corrompe la banca del árbol y recalcula solo ese scope.
        ContadorVenta::query()
            ->where('entidad_tipo', 'banca')
            ->where('entidad_id', $arbol['banca']->id)
            ->update(['acumulado_centavos' => 1]);

        app(RecontadorContadoresService::class)->recontar([
            new EntidadRef('banca', (int) $arbol['banca']->id),
        ]);

        $this->assertSame(1_000, $this->contador('banca', (int) $arbol['banca']->id, $juego));
        $this->assertSame(777, $this->contador('banca', (int) $otraBanca->id, $juego));
    }
}
