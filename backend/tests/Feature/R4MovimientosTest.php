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
use App\Services\MovimientoEntidadService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\ConsultasDeBloqueo;
use Tests\TestCase;

/**
 * Movimientos de entidad entre árboles con validación y recuento atómicos.
 *
 * Cada move se ejerce por la API real (hooks de los controllers) y verifica
 * los contadores de los ancestros viejos y nuevos, el contador propio de la
 * entidad movida y el contrato de rechazo 422 sin mutaciones.
 */
final class R4MovimientosTest extends TestCase
{
    use ConsultasDeBloqueo;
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
     * Árbol de prueba con dos ramas colgando del mismo super_master:
     *
     *   SM ── M1 ── B1 ── G1 ── A1 ── T1
     *      └─ M2 ── B2 ── G2 ── A2
     *
     * @return array{super: SuperMaster, master: Master, master2: Master, banca: Banca, banca2: Banca, grupo: Grupo, grupo2: Grupo, agencia: Agencia, agencia2: Agencia, taquilla: Taquilla}
     */
    private function arbol(): array
    {
        $super = SuperMaster::firstOrFail();

        $master = Master::query()->where('super_master_id', $super->id)->firstOrFail();
        $master2 = Master::create([
            'super_master_id' => $super->id,
            'name' => 'Master Dos',
            'code' => 'M-R4-2',
            'active' => true,
        ]);

        $banca = Banca::where('code', 'BT001')->firstOrFail();
        $banca->update(['master_id' => $master->id]);
        $banca2 = Banca::create([
            'name' => 'Banca Dos',
            'code' => 'BT002',
            'master_id' => $master2->id,
            'active' => true,
            'created_by' => $this->superUser()->id,
        ]);

        $grupo = Grupo::where('code', 'GT001')->firstOrFail();
        $grupo->update(['banca_id' => $banca->id]);
        $grupo2 = Grupo::create([
            'name' => 'Grupo Dos',
            'code' => 'GT002',
            'banca_id' => $banca2->id,
            'active' => true,
            'created_by' => $this->superUser()->id,
        ]);

        $agencia = Agencia::where('code', 'LT001')->firstOrFail();
        $agencia->update(['grupo_id' => $grupo->id]);
        $agencia2 = Agencia::create([
            'name' => 'Local Dos',
            'code' => 'LT002',
            'grupo_id' => $grupo2->id,
            'active' => true,
            'created_by' => $this->superUser()->id,
        ]);

        $taquilla = Taquilla::where('code', 'TT001')->firstOrFail();
        $taquilla->update([
            'grupo_id' => $grupo->id,
            'agencia_id' => $agencia->id,
            'active' => true,
        ]);

        return compact(
            'super', 'master', 'master2', 'banca', 'banca2',
            'grupo', 'grupo2', 'agencia', 'agencia2', 'taquilla',
        );
    }

    private function limpiarLimites(Juego $juego): void
    {
        JuegoLimite::where('juego_id', $juego->id)->delete();
    }

    private function limiteMaximo(string $tipo, int $entidadId, Juego $juego, float $maximo, string $moneda = 'bs'): JuegoLimite
    {
        return JuegoLimite::updateOrCreate(
            [
                'juego_id' => $juego->id,
                'entidad_tipo' => $tipo,
                'entidad_id' => $entidadId,
                'moneda' => $moneda,
            ],
            ['limite_maximo' => $maximo],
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

    public function test_move_grupo_recalcula_ancestros_viejos_y_nuevos_y_conserva_su_contador(): void
    {
        $arbol = $this->arbol();
        $juego = $this->juego();
        $this->tasa();
        $this->limpiarLimites($juego);

        $this->venta($arbol['taquilla'], $juego, 10);

        $this->assertSame(1_000, $this->contador('grupo', (int) $arbol['grupo']->id, $juego));
        $this->assertSame(1_000, $this->contador('banca', (int) $arbol['banca']->id, $juego));
        $this->assertSame(1_000, $this->contador('master', (int) $arbol['master']->id, $juego));
        $this->assertSame(1_000, $this->contador('super_master', (int) $arbol['super']->id, $juego));

        $this->actingAs($this->superUser(), 'sanctum')
            ->putJson('/api/v1/grupos/'.$arbol['grupo']->id, [
                'banca_id' => $arbol['banca2']->id,
                'reason_code' => 'business_decision',
            ])
            ->assertStatus(200)
            ->assertJsonPath('banca_id', $arbol['banca2']->id);

        $this->assertSame($arbol['banca2']->id, $arbol['grupo']->fresh()->banca_id);

        // Contador propio y subárbol movido: no cambian.
        $this->assertSame(1_000, $this->contador('grupo', (int) $arbol['grupo']->id, $juego));
        $this->assertSame(1_000, $this->contador('agencia', (int) $arbol['agencia']->id, $juego));
        $this->assertSame(1_000, $this->contador('taquilla', (int) $arbol['taquilla']->id, $juego));

        // Ancestros viejos: bajan el subárbol movido.
        $this->assertSame(0, $this->contador('banca', (int) $arbol['banca']->id, $juego));
        $this->assertSame(0, $this->contador('master', (int) $arbol['master']->id, $juego));

        // Ancestros nuevos: incluyen el subárbol.
        $this->assertSame(1_000, $this->contador('banca', (int) $arbol['banca2']->id, $juego));
        $this->assertSame(1_000, $this->contador('master', (int) $arbol['master2']->id, $juego));

        // Ancestro compartido: no se doble-cuenta.
        $this->assertSame(1_000, $this->contador('super_master', (int) $arbol['super']->id, $juego));
    }

    public function test_move_banca_recalcula_master_viejo_y_nuevo(): void
    {
        $arbol = $this->arbol();
        $juego = $this->juego();
        $this->tasa();
        $this->limpiarLimites($juego);

        $this->venta($arbol['taquilla'], $juego, 10);

        $this->actingAs($this->superUser(), 'sanctum')
            ->putJson('/api/v1/bancas/'.$arbol['banca']->id, [
                'master_id' => $arbol['master2']->id,
            ])
            ->assertStatus(200)
            ->assertJsonPath('master_id', $arbol['master2']->id);

        $this->assertSame($arbol['master2']->id, $arbol['banca']->fresh()->master_id);

        // El contador propio de la banca no cambia.
        $this->assertSame(1_000, $this->contador('banca', (int) $arbol['banca']->id, $juego));
        $this->assertSame(1_000, $this->contador('grupo', (int) $arbol['grupo']->id, $juego));

        $this->assertSame(0, $this->contador('master', (int) $arbol['master']->id, $juego));
        $this->assertSame(1_000, $this->contador('master', (int) $arbol['master2']->id, $juego));
        $this->assertSame(1_000, $this->contador('super_master', (int) $arbol['super']->id, $juego));
    }

    public function test_move_agencia_recalcula_grupo_banca_y_master(): void
    {
        $arbol = $this->arbol();
        $juego = $this->juego();
        $this->tasa();
        $this->limpiarLimites($juego);

        $this->venta($arbol['taquilla'], $juego, 10);

        $this->actingAs($this->superUser(), 'sanctum')
            ->putJson('/api/v1/agencias/'.$arbol['agencia']->id, [
                'grupo_id' => $arbol['grupo2']->id,
                'reason_code' => 'business_decision',
            ])
            ->assertStatus(200)
            ->assertJsonPath('grupo_id', $arbol['grupo2']->id);

        $this->assertSame($arbol['grupo2']->id, $arbol['agencia']->fresh()->grupo_id);

        // El contador propio del local no cambia.
        $this->assertSame(1_000, $this->contador('agencia', (int) $arbol['agencia']->id, $juego));

        $this->assertSame(0, $this->contador('grupo', (int) $arbol['grupo']->id, $juego));
        $this->assertSame(0, $this->contador('banca', (int) $arbol['banca']->id, $juego));
        $this->assertSame(0, $this->contador('master', (int) $arbol['master']->id, $juego));

        $this->assertSame(1_000, $this->contador('grupo', (int) $arbol['grupo2']->id, $juego));
        $this->assertSame(1_000, $this->contador('banca', (int) $arbol['banca2']->id, $juego));
        $this->assertSame(1_000, $this->contador('master', (int) $arbol['master2']->id, $juego));
        $this->assertSame(1_000, $this->contador('super_master', (int) $arbol['super']->id, $juego));
    }

    public function test_move_taquilla_recalcula_toda_la_cadena_de_ancestros(): void
    {
        $arbol = $this->arbol();
        $juego = $this->juego();
        $this->tasa();
        $this->limpiarLimites($juego);

        $this->venta($arbol['taquilla'], $juego, 10);

        $this->actingAs($this->superUser(), 'sanctum')
            ->putJson('/api/v1/taquillas/'.$arbol['taquilla']->id, [
                'grupo_id' => $arbol['grupo2']->id,
                'agencia_id' => $arbol['agencia2']->id,
                'reason_code' => 'business_decision',
            ])
            ->assertStatus(200)
            ->assertJsonPath('grupo_id', $arbol['grupo2']->id)
            ->assertJsonPath('agencia_id', $arbol['agencia2']->id);

        $this->assertSame($arbol['grupo2']->id, $arbol['taquilla']->fresh()->grupo_id);
        $this->assertSame($arbol['agencia2']->id, $arbol['taquilla']->fresh()->agencia_id);

        // El contador propio de la taquilla no cambia.
        $this->assertSame(1_000, $this->contador('taquilla', (int) $arbol['taquilla']->id, $juego));
        $this->assertSame(1_000, $this->contador('agencia', (int) $arbol['agencia2']->id, $juego));

        foreach ([
            ['agencia', (int) $arbol['agencia']->id],
            ['grupo', (int) $arbol['grupo']->id],
            ['banca', (int) $arbol['banca']->id],
            ['master', (int) $arbol['master']->id],
        ] as [$tipo, $id]) {
            $this->assertSame(0, $this->contador($tipo, $id, $juego), "Ancestro viejo {$tipo} debe bajar.");
        }

        foreach ([
            ['grupo', (int) $arbol['grupo2']->id],
            ['banca', (int) $arbol['banca2']->id],
            ['master', (int) $arbol['master2']->id],
            ['super_master', (int) $arbol['super']->id],
        ] as [$tipo, $id]) {
            $this->assertSame(1_000, $this->contador($tipo, $id, $juego), "Ancestro nuevo {$tipo} debe incluir el subárbol.");
        }
    }

    public function test_move_grupo_con_ventas_previas_en_el_destino_recomputa_sin_doble_contar(): void
    {
        $arbol = $this->arbol();
        $juego = $this->juego();
        $this->tasa();
        $this->limpiarLimites($juego);

        $taquillaDestino = Taquilla::create([
            'name' => 'Taquilla Dos',
            'code' => 'TT002',
            'grupo_id' => $arbol['grupo2']->id,
            'agencia_id' => $arbol['agencia2']->id,
            'activation_code' => 'R4TT002',
            'active' => true,
            'created_by' => $this->superUser()->id,
        ]);

        // 10 BS viajan con G1 y 7 BS ya vivían en el subárbol destino.
        $this->venta($arbol['taquilla'], $juego, 10);
        $this->venta($taquillaDestino, $juego, 7);

        $this->assertSame(700, $this->contador('banca', (int) $arbol['banca2']->id, $juego));

        $this->actingAs($this->superUser(), 'sanctum')
            ->putJson('/api/v1/grupos/'.$arbol['grupo']->id, [
                'banca_id' => $arbol['banca2']->id,
                'reason_code' => 'business_decision',
            ])
            ->assertStatus(200);

        // Recuento por reemplazo: 10 + 7, nunca una suma ingenua al contador.
        $this->assertSame(1_700, $this->contador('banca', (int) $arbol['banca2']->id, $juego));
        $this->assertSame(1_700, $this->contador('master', (int) $arbol['master2']->id, $juego));
        $this->assertSame(1_700, $this->contador('super_master', (int) $arbol['super']->id, $juego));
        $this->assertSame(0, $this->contador('banca', (int) $arbol['banca']->id, $juego));
    }

    public function test_move_rechazado_por_ventas_post_move_supera_el_maximo_del_ancestro_nuevo(): void
    {
        $arbol = $this->arbol();
        $juego = $this->juego();
        $this->tasa();
        $this->limpiarLimites($juego);

        $this->venta($arbol['taquilla'], $juego, 10);
        $limite = $this->limiteMaximo('banca', (int) $arbol['banca2']->id, $juego, 5);

        $response = $this->actingAs($this->superUser(), 'sanctum')
            ->putJson('/api/v1/grupos/'.$arbol['grupo']->id, [
                'banca_id' => $arbol['banca2']->id,
                'reason_code' => 'business_decision',
            ]);

        $response->assertStatus(422);

        $mensaje = (string) $response->json('message');

        // Contrato S8: entidad movida, destino, juego, moneda, acumulado y máximo.
        $this->assertStringContainsString('No se puede mover', $mensaje);
        $this->assertStringContainsString('grupo', $mensaje);
        $this->assertStringContainsString((string) $arbol['grupo']->name, $mensaje);
        $this->assertStringContainsString((string) $arbol['banca2']->name, $mensaje);
        $this->assertStringContainsString('Lotto Activo', $mensaje);
        $this->assertStringContainsString('BS', $mensaje);
        $this->assertStringContainsString('(10)', $mensaje);
        $this->assertStringContainsString('(5)', $mensaje);

        // Sin mutación de entidad, contadores ni configuración.
        $this->assertSame($arbol['banca']->id, $arbol['grupo']->fresh()->banca_id);
        $this->assertSame(1_000, $this->contador('banca', (int) $arbol['banca']->id, $juego));
        $this->assertSame(0, $this->contador('banca', (int) $arbol['banca2']->id, $juego));
        $this->assertSame(1_000, $this->contador('grupo', (int) $arbol['grupo']->id, $juego));
        $this->assertSame(5.0, (float) $limite->fresh()->limite_maximo);
    }

    public function test_move_rechazado_por_override_de_configuracion_que_supera_al_nuevo_padre(): void
    {
        $arbol = $this->arbol();
        $juego = $this->juego();
        $this->tasa();
        $this->limpiarLimites($juego);

        $this->venta($arbol['taquilla'], $juego, 10);

        // Override propio del grupo: 30 minutos; la banca destino permite 5.
        $this->definirConfiguracion($arbol['grupo'], ['tiempo_eliminacion' => 30]);
        $this->definirConfiguracion($arbol['banca2'], ['tiempo_eliminacion' => 5]);

        $response = $this->actingAs($this->superUser(), 'sanctum')
            ->putJson('/api/v1/grupos/'.$arbol['grupo']->id, [
                'banca_id' => $arbol['banca2']->id,
                'reason_code' => 'business_decision',
            ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors('tiempo_eliminacion');

        // Sin mutación de entidad, contadores ni configuración.
        $this->assertSame($arbol['banca']->id, $arbol['grupo']->fresh()->banca_id);
        $this->assertSame(30, (int) $arbol['grupo']->fresh()->tiempo_eliminacion);
        $this->assertSame(1_000, $this->contador('banca', (int) $arbol['banca']->id, $juego));
        $this->assertSame(0, $this->contador('banca', (int) $arbol['banca2']->id, $juego));
    }

    public function test_move_sin_ventas_es_valido_y_no_crea_contadores(): void
    {
        $arbol = $this->arbol();

        $this->actingAs($this->superUser(), 'sanctum')
            ->putJson('/api/v1/grupos/'.$arbol['grupo']->id, [
                'banca_id' => $arbol['banca2']->id,
                'reason_code' => 'business_decision',
            ])
            ->assertStatus(200);

        $this->assertSame($arbol['banca2']->id, $arbol['grupo']->fresh()->banca_id);
        $this->assertSame(0, ContadorVenta::count());
    }

    /**
     * Best-effort de concurrencia: no se puede sostener una segunda conexión
     * real dentro de `RefreshDatabase` (los fixtures viven en la transacción
     * del test y la segunda conexión no los ve). Se verifica el contrato de
     * locks que serializa venta/move: la venta toma un lock COMPARTIDO de su
     * banca raíz.
     */
    public function test_venta_adquiere_lock_compartido_de_la_banca_raiz(): void
    {
        $arbol = $this->arbol();
        $juego = $this->juego();
        $this->tasa();
        $this->limpiarLimites($juego);

        $consultas = [];
        DB::listen(function ($query) use (&$consultas): void {
            $consultas[] = strtolower($query->sql);
        });

        $this->venta($arbol['taquilla'], $juego, 10);

        $this->assertTrue(
            collect($consultas)->contains(
                fn (string $sql): bool => $this->consultaLeeTabla($sql, 'bancas')
                    && ! str_contains($sql, 'join')
                    && $this->consultaTomaLockDeFila($sql),
            ),
            'La venta debe tomar un lock compartido PURO (sin joins) sobre la banca raíz.',
        );
    }

    /**
     * Best-effort de concurrencia: el move bloquea en orden las bancas
     * vieja/nueva, los contadores afectados y las apuestas del subárbol
     * (lectura bloqueante que evita perder ventas concurrentes).
     */
    public function test_move_adquiere_locks_de_bancas_contadores_y_apuestas(): void
    {
        $arbol = $this->arbol();
        $juego = $this->juego();
        $this->tasa();
        $this->limpiarLimites($juego);

        $this->venta($arbol['taquilla'], $juego, 10);

        $consultas = [];
        DB::listen(function ($query) use (&$consultas): void {
            $consultas[] = strtolower($query->sql);
        });

        app(MovimientoEntidadService::class)->moverGrupo($arbol['grupo'], (int) $arbol['banca2']->id);

        $indiceBancas = null;
        $indiceApuestas = null;
        $indiceContadores = null;

        foreach ($consultas as $i => $sql) {
            if ($indiceBancas === null && $this->consultaLeeTabla($sql, 'bancas') && $this->consultaTomaLockExclusivo($sql)) {
                $indiceBancas = $i;
            }

            if ($indiceApuestas === null && $this->consultaLeeTabla($sql, 'apuestas') && $this->consultaTomaLockExclusivo($sql)) {
                $indiceApuestas = $i;
            }

            if ($indiceContadores === null && $this->consultaLeeTabla($sql, 'contadores_ventas') && $this->consultaTomaLockExclusivo($sql)) {
                $indiceContadores = $i;
            }
        }

        $this->assertNotNull($indiceBancas, 'El move debe bloquear las bancas vieja/nueva.');
        $this->assertNotNull($indiceApuestas, 'El move debe leer bloqueando las apuestas del subárbol.');
        $this->assertNotNull($indiceContadores, 'El move debe bloquear los contadores afectados.');
        $this->assertLessThan($indiceApuestas, $indiceBancas, 'El orden debe ser banca → apuestas.');
        $this->assertLessThan($indiceContadores, $indiceApuestas, 'El orden debe ser apuestas → contadores (alineado con la anulación).');
    }
}
