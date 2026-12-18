<?php

namespace Tests\Feature;

use App\Models\Agencia;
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
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Mover una banca exige que el master destino caiga dentro del alcance de
 * gestión del actor, además de existir.
 *
 * Un destino fuera de ese alcance se rechaza con el mismo contrato de
 * denegación por alcance del endpoint (403 + `No tienes permiso para modificar
 * esta banca.`) y sin mutar banca, configuración, contadores ni auditoría.
 * Enviar el master actual no es un movimiento: el update sigue aplicando el
 * resto de cambios.
 */
final class DestinoBancaEnAlcanceTest extends TestCase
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

    private function masterUser(): User
    {
        $user = User::where('email', 'master@lotto.com')->firstOrFail();
        $user->assignRole('master');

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
     * Árbol sembrado con la cadena completa hasta una taquilla activa, para
     * que una venta deje contadores en la banca y en su master.
     *
     * @return array{super: SuperMaster, master: Master, banca: Banca, grupo: Grupo, agencia: Agencia, taquilla: Taquilla}
     */
    private function arbol(): array
    {
        $super = SuperMaster::firstOrFail();
        $master = Master::query()->where('super_master_id', $super->id)->firstOrFail();

        $banca = Banca::where('code', 'BT001')->firstOrFail();
        $banca->update(['master_id' => $master->id, 'tiempo_eliminacion' => null]);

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

    private function limpiarLimites(Juego $juego): void
    {
        JuegoLimite::where('juego_id', $juego->id)->delete();
    }

    private function venta(Taquilla $taquilla, Juego $juego, float $bs): void
    {
        app(ApuestaService::class)->createApuesta([
            'juego_id' => $juego->id,
            'combinacion' => ['animal' => 'Delfín', 'numero' => 42],
            'amount_bs' => $bs,
            'amount_usd' => 0,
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

    private function eventosDeAuditoriaDeBanca(int $bancaId): int
    {
        return DB::table('audit_events')
            ->where('entity_type', 'banca')
            ->where('entity_id', $bancaId)
            ->count();
    }

    /**
     * Configuración propia de la banca en la tabla genérica: cualquier
     * escritura de configuración deja rastro acá, se rechace o no el update.
     *
     * @return array<string, mixed>
     */
    private function configuracionDeBanca(int $bancaId): array
    {
        return DB::table('configuraciones_entidad')
            ->where('entidad_tipo', 'banca')
            ->where('entidad_id', $bancaId)
            ->orderBy('clave')
            ->pluck('valor', 'clave')
            ->all();
    }

    public function test_mover_banca_a_master_de_otro_arbol_es_rechazado_y_no_muta_nada(): void
    {
        $arbol = $this->arbol();
        $juego = $this->juego();
        $this->tasa();
        $this->limpiarLimites($juego);
        $this->venta($arbol['taquilla'], $juego, 10);

        $masterAjenoId = $this->masterAjenoId();
        $eventosAntes = $this->eventosDeAuditoriaDeBanca((int) $arbol['banca']->id);
        $bancaOriginal = $arbol['banca']->fresh();
        $configuracionAntes = $this->configuracionDeBanca((int) $arbol['banca']->id);
        $contadorBancaAntes = $this->contador('banca', (int) $arbol['banca']->id, $juego);

        $this->assertSame(1_000, $this->contador('master', (int) $arbol['master']->id, $juego));
        $this->assertSame(0, $this->contador('master', $masterAjenoId, $juego));
        $this->assertSame(1_000, $contadorBancaAntes);

        $response = $this->actingAs($this->superUser(), 'sanctum')
            ->putJson('/api/v1/bancas/'.$arbol['banca']->id, [
                'master_id' => $masterAjenoId,
                'name' => 'Intento de mudanza a otro árbol',
                'tiempo_eliminacion' => 45,
            ]);

        $response->assertStatus(403)
            ->assertJsonPath('message', 'No tienes permiso para modificar esta banca.');

        $banca = $arbol['banca']->fresh();

        $this->assertSame($arbol['master']->id, $banca->master_id);
        $this->assertSame($bancaOriginal->name, $banca->name);
        $this->assertSame($bancaOriginal->tiempo_eliminacion, $banca->tiempo_eliminacion);
        $this->assertSame($configuracionAntes, $this->configuracionDeBanca((int) $arbol['banca']->id));
        $this->assertSame($contadorBancaAntes, $this->contador('banca', (int) $arbol['banca']->id, $juego));
        $this->assertSame($eventosAntes, $this->eventosDeAuditoriaDeBanca((int) $arbol['banca']->id));
        $this->assertSame(1_000, $this->contador('master', (int) $arbol['master']->id, $juego));
        $this->assertSame(0, $this->contador('master', $masterAjenoId, $juego));
    }

    public function test_mover_banca_a_master_hermano_es_rechazado_para_actor_master(): void
    {
        $arbol = $this->arbol();
        $juego = $this->juego();
        $this->tasa();
        $this->limpiarLimites($juego);
        $this->venta($arbol['taquilla'], $juego, 10);

        // Hermano del master del actor: comparte super, no el alcance del rol.
        $hermano = Master::factory()->create([
            'super_master_id' => $arbol['super']->id,
        ]);
        $eventosAntes = $this->eventosDeAuditoriaDeBanca((int) $arbol['banca']->id);
        $bancaOriginal = $arbol['banca']->fresh();
        $configuracionAntes = $this->configuracionDeBanca((int) $arbol['banca']->id);
        $contadorBancaAntes = $this->contador('banca', (int) $arbol['banca']->id, $juego);

        $this->assertSame(1_000, $this->contador('master', (int) $arbol['master']->id, $juego));
        $this->assertSame(0, $this->contador('master', (int) $hermano->id, $juego));
        $this->assertSame(1_000, $contadorBancaAntes);

        $response = $this->actingAs($this->masterUser(), 'sanctum')
            ->putJson('/api/v1/bancas/'.$arbol['banca']->id, [
                'master_id' => $hermano->id,
                'name' => 'Intento de mudanza a master hermano',
                'tiempo_eliminacion' => 45,
            ]);

        $response->assertStatus(403)
            ->assertJsonPath('message', 'No tienes permiso para modificar esta banca.');

        $banca = $arbol['banca']->fresh();

        $this->assertSame($arbol['master']->id, $banca->master_id);
        $this->assertSame($bancaOriginal->name, $banca->name);
        $this->assertSame($bancaOriginal->tiempo_eliminacion, $banca->tiempo_eliminacion);
        $this->assertSame($configuracionAntes, $this->configuracionDeBanca((int) $arbol['banca']->id));
        $this->assertSame($contadorBancaAntes, $this->contador('banca', (int) $arbol['banca']->id, $juego));
        $this->assertSame($eventosAntes, $this->eventosDeAuditoriaDeBanca((int) $arbol['banca']->id));
        $this->assertSame(1_000, $this->contador('master', (int) $arbol['master']->id, $juego));
        $this->assertSame(0, $this->contador('master', (int) $hermano->id, $juego));
    }

    public function test_actualizar_banca_con_su_master_actual_no_dispara_rechazo_por_destino(): void
    {
        $arbol = $this->arbol();

        $response = $this->actingAs($this->masterUser(), 'sanctum')
            ->putJson('/api/v1/bancas/'.$arbol['banca']->id, [
                'master_id' => $arbol['master']->id,
                'name' => 'Banca Renombrada',
            ]);

        $response->assertStatus(200)
            ->assertJsonPath('master_id', $arbol['master']->id);

        $this->assertSame('Banca Renombrada', $arbol['banca']->fresh()->name);
    }
}
