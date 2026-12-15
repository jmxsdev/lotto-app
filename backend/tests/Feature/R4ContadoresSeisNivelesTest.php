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
use App\Services\TicketAnulacionService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * R4 — contadores always-register sobre la cadena completa de seis niveles.
 */
final class R4ContadoresSeisNivelesTest extends TestCase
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

    /**
     * @return array{super: SuperMaster, master: Master, banca: Banca, grupo: Grupo, agencia: Agencia, taquilla: Taquilla}
     */
    private function arbol(): array
    {
        $super = SuperMaster::firstOrFail();
        $master = Master::where('super_master_id', $super->id)->firstOrFail();
        $banca = Banca::where('code', 'BT001')->firstOrFail();
        $grupo = Grupo::where('code', 'GT001')->firstOrFail();
        $agencia = Agencia::where('code', 'LT001')->firstOrFail();
        $taquilla = Taquilla::where('code', 'TT001')->firstOrFail();

        $banca->update(['master_id' => $master->id]);
        $grupo->update(['banca_id' => $banca->id]);
        $agencia->update(['grupo_id' => $grupo->id]);
        $taquilla->update([
            'grupo_id' => $grupo->id,
            'agencia_id' => $agencia->id,
            'active' => true,
        ]);

        return compact('super', 'master', 'banca', 'grupo', 'agencia', 'taquilla');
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

    private function limpiarLimites(Juego $juego): void
    {
        JuegoLimite::where('juego_id', $juego->id)->delete();
    }

    private function crearLimite(
        string $tipo,
        int $entidadId,
        Juego $juego,
        ?float $minimo,
        ?float $maximo,
        string $moneda = 'bs',
    ): void {
        JuegoLimite::updateOrCreate(
            [
                'juego_id' => $juego->id,
                'entidad_tipo' => $tipo,
                'entidad_id' => $entidadId,
                'moneda' => $moneda,
            ],
            ['limite_minimo' => $minimo, 'limite_maximo' => $maximo],
        );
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
     * @param  array{super: SuperMaster, master: Master, banca: Banca, grupo: Grupo, agencia: Agencia, taquilla: Taquilla}  $arbol
     * @return array<int, array{0: string, 1: int}>
     */
    private function niveles(array $arbol): array
    {
        return [
            ['super_master', (int) $arbol['super']->id],
            ['master', (int) $arbol['master']->id],
            ['banca', (int) $arbol['banca']->id],
            ['grupo', (int) $arbol['grupo']->id],
            ['agencia', (int) $arbol['agencia']->id],
            ['taquilla', (int) $arbol['taquilla']->id],
        ];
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

    public function test_venta_sin_limites_incrementa_y_anulacion_decrementa_los_seis_niveles(): void
    {
        $arbol = $this->arbol();
        $juego = $this->juego();
        $this->tasa();
        $this->limpiarLimites($juego);

        $apuesta = $this->venta($arbol['taquilla'], $juego, 10);

        foreach ($this->niveles($arbol) as [$tipo, $id]) {
            $this->assertSame(1_000, $this->contador($tipo, $id, $juego), "Nivel {$tipo} sin límite debe acumular.");
        }

        app(ApuestaService::class)->revertirContadores($apuesta);

        foreach ($this->niveles($arbol) as [$tipo, $id]) {
            $this->assertSame(0, $this->contador($tipo, $id, $juego), "Nivel {$tipo} debe decrementar sin límite.");
        }
    }

    public function test_venta_con_limites_en_los_seis_niveles_acumula_y_anulacion_revierte(): void
    {
        $arbol = $this->arbol();
        $juego = $this->juego();
        $this->tasa();
        $this->limpiarLimites($juego);

        foreach ($this->niveles($arbol) as [$tipo, $id]) {
            $this->crearLimite($tipo, $id, $juego, 0, 1_000);
        }

        $apuesta = $this->venta($arbol['taquilla'], $juego, 10);

        foreach ($this->niveles($arbol) as [$tipo, $id]) {
            $this->assertSame(1_000, $this->contador($tipo, $id, $juego), "Nivel {$tipo} con límite debe acumular.");
        }

        app(TicketAnulacionService::class)->anularApuestaSuelta(
            $apuesta,
            $this->superUser(),
            ['motivo' => 'Error del operador'],
        );

        foreach ($this->niveles($arbol) as [$tipo, $id]) {
            $this->assertSame(0, $this->contador($tipo, $id, $juego), "Nivel {$tipo} debe revertir en la anulación.");
        }
    }

    public function test_venta_rechazada_por_maximo_intermedio_revierte_todos_los_contadores(): void
    {
        $arbol = $this->arbol();
        $juego = $this->juego();
        $this->tasa();
        $this->limpiarLimites($juego);

        // Todos los niveles permiten 1000 BS salvo el grupo, que corta en 50.
        foreach ($this->niveles($arbol) as [$tipo, $id]) {
            $this->crearLimite($tipo, $id, $juego, 0, $tipo === 'grupo' ? 50 : 1_000);
        }

        try {
            $this->venta($arbol['taquilla'], $juego, 60);
            $this->fail('La venta debía rechazarse por el máximo del grupo.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('límite acumulado', $e->getMessage());
        }

        $this->assertSame(0, ContadorVenta::count(), 'Una venta rechazada no debe dejar contadores.');
        $this->assertSame(0, Apuesta::count(), 'Una venta rechazada no debe persistir la apuesta.');
    }

    public function test_venta_mixta_bs_usd_solo_afecta_las_monedas_usadas(): void
    {
        $arbol = $this->arbol();
        $juego = $this->juego();
        $this->tasa();
        $this->limpiarLimites($juego);

        foreach ($this->niveles($arbol) as [$tipo, $id]) {
            $this->crearLimite($tipo, $id, $juego, 0, 1_000, 'bs');
            $this->crearLimite($tipo, $id, $juego, 0, 1_000, 'usd');
        }

        $this->venta($arbol['taquilla'], $juego, 10, 2);

        foreach ($this->niveles($arbol) as [$tipo, $id]) {
            $this->assertSame(1_000, $this->contador($tipo, $id, $juego, 'bs'));
            $this->assertSame(200, $this->contador($tipo, $id, $juego, 'usd'));
        }
    }
}
