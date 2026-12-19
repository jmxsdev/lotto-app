<?php

namespace Tests\Feature;

use App\Models\Agencia;
use App\Models\Apuesta;
use App\Models\Banca;
use App\Models\ConfiguracionEntidad;
use App\Models\ContadorVenta;
use App\Models\Grupo;
use App\Models\Juego;
use App\Models\JuegoLimite;
use App\Models\Master;
use App\Models\SuperMaster;
use App\Models\Taquilla;
use App\Models\User;
use App\Services\ConfiguracionEntidadService;
use App\Services\MovimientoEntidadService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Concerns\ConsultasDeBloqueo;
use Tests\TestCase;

/**
 * Correcciones de auditoría de movimientos de entidad:
 * locks del subárbol completo de bancas de los ancestros viejos/nuevos,
 * validación de los límites del subárbol movido contra los ancestros nuevos
 * y validación de overrides de configuración de los descendientes.
 */
final class R4MovimientosAuditoriaTest extends TestCase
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

    /**
     * Árbol de prueba con bancas hermanas bajo el master viejo, el master
     * nuevo y un tercer master bajo el mismo super_master:
     *
     *   SM ── M1 ── B1 ── G1 ── A1 ── T1
     *      │      └─ B1H
     *      ├─ M2 ── B2
     *      │      └─ B2H
     *      └─ M3 ── B3
     *
     * @return array<string, mixed>
     */
    private function arbol(): array
    {
        $super = SuperMaster::firstOrFail();
        $actor = $this->superUser();

        $master = Master::query()->where('super_master_id', $super->id)->firstOrFail();
        $master2 = Master::create([
            'super_master_id' => $super->id,
            'name' => 'Master Dos Auditoria',
            'code' => 'M-AUD-2',
            'active' => true,
        ]);
        $master3 = Master::create([
            'super_master_id' => $super->id,
            'name' => 'Master Tres Auditoria',
            'code' => 'M-AUD-3',
            'active' => true,
        ]);

        $banca = Banca::where('code', 'BT001')->firstOrFail();
        $banca->update(['master_id' => $master->id, 'tiempo_eliminacion' => null]);

        $bancaHermana = Banca::create([
            'name' => 'Banca Hermana Vieja',
            'code' => 'B-AUD-H1',
            'master_id' => $master->id,
            'active' => true,
            'created_by' => $actor->id,
        ]);
        $banca2 = Banca::create([
            'name' => 'Banca Dos Auditoria',
            'code' => 'B-AUD-2',
            'master_id' => $master2->id,
            'active' => true,
            'created_by' => $actor->id,
        ]);
        $banca2Hermana = Banca::create([
            'name' => 'Banca Hermana Nueva',
            'code' => 'B-AUD-H2',
            'master_id' => $master2->id,
            'active' => true,
            'created_by' => $actor->id,
        ]);
        $bancaSuper = Banca::create([
            'name' => 'Banca Tercer Master',
            'code' => 'B-AUD-3',
            'master_id' => $master3->id,
            'active' => true,
            'created_by' => $actor->id,
        ]);

        $grupo = Grupo::where('code', 'GT001')->firstOrFail();
        $grupo->update([
            'banca_id' => $banca->id,
            'tiempo_eliminacion' => null,
            'vigencia_premios' => null,
            'monedas_permitidas' => null,
        ]);

        $agencia = Agencia::where('code', 'LT001')->firstOrFail();
        $agencia->update(['grupo_id' => $grupo->id]);

        $taquilla = Taquilla::where('code', 'TT001')->firstOrFail();
        $taquilla->update([
            'grupo_id' => $grupo->id,
            'agencia_id' => $agencia->id,
            'active' => true,
            'tiempo_eliminacion' => null,
            'vigencia_premios' => null,
        ]);

        return compact(
            'super', 'master', 'master2', 'master3',
            'banca', 'bancaHermana', 'banca2', 'banca2Hermana', 'bancaSuper',
            'grupo', 'agencia', 'taquilla',
        );
    }

    private function limpiarLimites(Juego $juego): void
    {
        JuegoLimite::where('juego_id', $juego->id)->delete();
    }

    /**
     * @param  array<string, mixed>  $valores
     */
    private function limite(string $tipo, int $entidadId, Juego $juego, array $valores, string $moneda = 'bs'): JuegoLimite
    {
        return JuegoLimite::updateOrCreate(
            [
                'juego_id' => $juego->id,
                'entidad_tipo' => $tipo,
                'entidad_id' => $entidadId,
                'moneda' => $moneda,
            ],
            $valores,
        );
    }

    public function test_move_bloquea_bancas_hermanas_de_los_subarboles_viejo_y_nuevo(): void
    {
        $arbol = $this->arbol();
        $this->limpiarLimites($this->juego());

        $bloqueos = [];
        DB::listen(function ($query) use (&$bloqueos): void {
            $sql = strtolower($query->sql);

            if ($this->consultaLeeTabla($sql, 'bancas')
                && $this->consultaTomaLockExclusivo($sql)
                && ! str_contains($sql, 'join')) {
                $bloqueos[] = (int) ($query->bindings[0] ?? 0);
            }
        });

        app(MovimientoEntidadService::class)->moverGrupo($arbol['grupo'], (int) $arbol['banca2']->id);

        foreach (['banca', 'bancaHermana', 'banca2', 'banca2Hermana', 'bancaSuper'] as $clave) {
            $this->assertContains(
                (int) $arbol[$clave]->id,
                $bloqueos,
                "El move debe bloquear la banca '{$clave}' del subárbol afectado.",
            );
        }

        $ordenados = $bloqueos;
        sort($ordenados);
        $this->assertSame($ordenados, $bloqueos, 'Las bancas deben bloquearse en orden ascendente de id.');
        $this->assertSame(count($bloqueos), count(array_unique($bloqueos)), 'El lock de cada banca no debe repetirse.');
        $this->assertSame((int) $arbol['banca2']->id, (int) $arbol['grupo']->fresh()->banca_id);
    }

    public function test_move_rechaza_grupo_cuyo_maximo_supera_el_maximo_de_la_banca_destino(): void
    {
        $arbol = $this->arbol();
        $juego = $this->juego();
        $this->limpiarLimites($juego);

        $this->limite('grupo', (int) $arbol['grupo']->id, $juego, ['limite_maximo' => 500]);
        $this->limite('banca', (int) $arbol['banca2']->id, $juego, ['limite_maximo' => 100]);

        $response = $this->actingAs($this->superUser(), 'sanctum')
            ->putJson('/api/v1/grupos/'.$arbol['grupo']->id, [
                'banca_id' => $arbol['banca2']->id,
                'reason_code' => 'business_decision',
            ]);

        $response->assertStatus(422);
        $mensaje = (string) $response->json('message');

        $this->assertStringContainsString('No se puede mover', $mensaje);
        $this->assertStringContainsString('grupo', $mensaje);
        $this->assertStringContainsString((string) $arbol['grupo']->name, $mensaje);
        $this->assertStringContainsString('(id '.$arbol['grupo']->id.')', $mensaje);
        $this->assertStringContainsString('banca', $mensaje);
        $this->assertStringContainsString((string) $arbol['banca2']->name, $mensaje);
        $this->assertStringContainsString('Lotto Activo', $mensaje);
        $this->assertStringContainsString('BS', $mensaje);
        $this->assertStringContainsString('500', $mensaje);
        $this->assertStringContainsString('100', $mensaje);

        $this->assertSame((int) $arbol['banca']->id, (int) $arbol['grupo']->fresh()->banca_id);
        $this->assertSame(500.0, (float) $this->limiteValor('grupo', (int) $arbol['grupo']->id, $juego, 'limite_maximo'));
    }

    public function test_move_rechaza_taquilla_descendiente_cuyo_maximo_supera_el_maximo_de_la_banca_destino(): void
    {
        $arbol = $this->arbol();
        $juego = $this->juego();
        $this->limpiarLimites($juego);

        $this->limite('taquilla', (int) $arbol['taquilla']->id, $juego, ['limite_maximo' => 500]);
        $this->limite('banca', (int) $arbol['banca2']->id, $juego, ['limite_maximo' => 100]);

        $response = $this->actingAs($this->superUser(), 'sanctum')
            ->putJson('/api/v1/grupos/'.$arbol['grupo']->id, [
                'banca_id' => $arbol['banca2']->id,
                'reason_code' => 'business_decision',
            ]);

        $response->assertStatus(422);
        $mensaje = (string) $response->json('message');

        $this->assertStringContainsString('taquilla', $mensaje);
        $this->assertStringContainsString((string) $arbol['taquilla']->name, $mensaje);
        $this->assertStringContainsString('(id '.$arbol['taquilla']->id.')', $mensaje);
        $this->assertStringContainsString((string) $arbol['grupo']->name, $mensaje);
        $this->assertStringContainsString((string) $arbol['banca2']->name, $mensaje);
        $this->assertStringContainsString('Lotto Activo', $mensaje);
        $this->assertStringContainsString('BS', $mensaje);
        $this->assertStringContainsString('500', $mensaje);
        $this->assertStringContainsString('100', $mensaje);

        $this->assertSame((int) $arbol['banca']->id, (int) $arbol['grupo']->fresh()->banca_id);
        $this->assertSame(500.0, (float) $this->limiteValor('taquilla', (int) $arbol['taquilla']->id, $juego, 'limite_maximo'));
    }

    public function test_move_usa_los_limites_no_nulos_de_todos_los_ancestros_nuevos(): void
    {
        $arbol = $this->arbol();
        $juego = $this->juego();
        $this->limpiarLimites($juego);

        // La banca destino tiene fila para el juego/moneda con max nulo; el
        // master nuevo tiene el max real. No debe cortarse en el nulo.
        $this->limite('banca', (int) $arbol['banca2']->id, $juego, ['limite_minimo' => 0, 'limite_maximo' => null]);
        $this->limite('master', (int) $arbol['master2']->id, $juego, ['limite_maximo' => 100]);
        $this->limite('grupo', (int) $arbol['grupo']->id, $juego, ['limite_maximo' => 500]);

        $response = $this->actingAs($this->superUser(), 'sanctum')
            ->putJson('/api/v1/grupos/'.$arbol['grupo']->id, [
                'banca_id' => $arbol['banca2']->id,
                'reason_code' => 'business_decision',
            ]);

        $response->assertStatus(422);
        $mensaje = (string) $response->json('message');

        $this->assertStringContainsString('Master Dos Auditoria', $mensaje);
        $this->assertStringContainsString('500', $mensaje);
        $this->assertStringContainsString('100', $mensaje);
        $this->assertSame((int) $arbol['banca']->id, (int) $arbol['grupo']->fresh()->banca_id);
    }

    public function test_move_acepta_grupo_con_maximo_menor_que_la_banca_destino(): void
    {
        $arbol = $this->arbol();
        $juego = $this->juego();
        $this->limpiarLimites($juego);

        $this->limite('grupo', (int) $arbol['grupo']->id, $juego, ['limite_maximo' => 50]);
        $this->limite('banca', (int) $arbol['banca2']->id, $juego, ['limite_maximo' => 100]);

        $this->actingAs($this->superUser(), 'sanctum')
            ->putJson('/api/v1/grupos/'.$arbol['grupo']->id, [
                'banca_id' => $arbol['banca2']->id,
                'reason_code' => 'business_decision',
            ])
            ->assertStatus(200)
            ->assertJsonPath('banca_id', (int) $arbol['banca2']->id);

        $this->assertSame((int) $arbol['banca2']->id, (int) $arbol['grupo']->fresh()->banca_id);
        $this->assertSame(50.0, (float) $this->limiteValor('grupo', (int) $arbol['grupo']->id, $juego, 'limite_maximo'));
        $this->assertSame(100.0, (float) $this->limiteValor('banca', (int) $arbol['banca2']->id, $juego, 'limite_maximo'));
    }

    public function test_move_rechaza_override_de_tiempo_de_taquilla_descendiente_contra_la_banca_destino(): void
    {
        $arbol = $this->arbol();
        $juego = $this->juego();
        $this->limpiarLimites($juego);
        $actor = $this->superUser();
        $configuracion = app(ConfiguracionEntidadService::class);

        $configuracion->guardar('banca', $arbol['banca2'], ['tiempo_eliminacion' => 5], $actor);
        $configuracion->guardar('taquilla', $arbol['taquilla'], ['tiempo_eliminacion' => 30], $actor);

        $response = $this->actingAs($actor, 'sanctum')
            ->putJson('/api/v1/grupos/'.$arbol['grupo']->id, [
                'banca_id' => $arbol['banca2']->id,
                'reason_code' => 'business_decision',
            ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors('tiempo_eliminacion');

        $texto = implode(' ', (array) $response->json('errors.tiempo_eliminacion'));
        $this->assertStringContainsString('taquilla', $texto);
        $this->assertStringContainsString((string) $arbol['taquilla']->name, $texto);
        $this->assertStringContainsString('(id '.$arbol['taquilla']->id, $texto);

        // Rollback total: entidad, configuración y contadores intactos.
        $this->assertSame((int) $arbol['banca']->id, (int) $arbol['grupo']->fresh()->banca_id);
        $this->assertSame(30, (int) $arbol['taquilla']->fresh()->tiempo_eliminacion);
        $this->assertSame(5, (int) $arbol['banca2']->fresh()->tiempo_eliminacion);
        $this->assertSame(30, (int) ConfiguracionEntidad::query()
            ->where('entidad_tipo', 'taquilla')
            ->where('entidad_id', $arbol['taquilla']->id)
            ->where('clave', 'tiempo_eliminacion')
            ->value('valor'));
        $this->assertSame(0, ContadorVenta::count());
    }

    public function test_move_acepta_override_de_taquilla_descendiente_dentro_del_limite_de_la_banca_destino(): void
    {
        $arbol = $this->arbol();
        $juego = $this->juego();
        $this->limpiarLimites($juego);
        $actor = $this->superUser();
        $configuracion = app(ConfiguracionEntidadService::class);

        $configuracion->guardar('banca', $arbol['banca2'], ['tiempo_eliminacion' => 5], $actor);
        $configuracion->guardar('taquilla', $arbol['taquilla'], ['tiempo_eliminacion' => 4], $actor);

        $this->actingAs($actor, 'sanctum')
            ->putJson('/api/v1/grupos/'.$arbol['grupo']->id, [
                'banca_id' => $arbol['banca2']->id,
                'reason_code' => 'business_decision',
            ])
            ->assertStatus(200)
            ->assertJsonPath('banca_id', (int) $arbol['banca2']->id);

        $this->assertSame((int) $arbol['banca2']->id, (int) $arbol['grupo']->fresh()->banca_id);
        $this->assertSame(4, (int) $arbol['taquilla']->fresh()->tiempo_eliminacion);
    }

    public function test_segundo_move_concurrente_con_instancia_obsoleta_devuelve_422_sin_doble_conteo(): void
    {
        $arbol = $this->arbol();
        $juego = $this->juego();
        $this->limpiarLimites($juego);

        Apuesta::create([
            'taquilla_id' => $arbol['taquilla']->id,
            'juego_id' => $juego->id,
            'combinacion' => ['animal' => 'Delfín', 'numero' => 42],
            'amount_bs' => 10,
            'amount_usd' => 0,
            'exchange_rate_applied' => 36.50,
            'total_bs_equivalent' => 10,
            'estado' => 'pendiente',
            'fecha_hora' => now(),
            'sorteo_hora' => now()->addHour(),
        ]);

        // El request 2 leyó el grupo antes de que el request 1 lo moviera.
        $obsoleto = Grupo::findOrFail($arbol['grupo']->id);

        app(MovimientoEntidadService::class)->moverGrupo(
            Grupo::findOrFail($arbol['grupo']->id),
            (int) $arbol['banca2']->id,
        );

        $this->assertSame((int) $arbol['banca2']->id, (int) $arbol['grupo']->fresh()->banca_id);
        $this->assertSame(1_000, (int) ContadorVenta::query()
            ->where('entidad_tipo', 'banca')
            ->where('entidad_id', $arbol['banca2']->id)
            ->where('juego_id', $juego->id)
            ->where('moneda', 'bs')
            ->value('acumulado_centavos'));

        try {
            app(MovimientoEntidadService::class)->moverGrupo(
                $obsoleto,
                (int) $arbol['bancaSuper']->id,
            );
            $this->fail('Un segundo move con el padre obsoleto debe rechazarse con 422.');
        } catch (HttpException $e) {
            $this->assertSame(422, $e->getStatusCode());
        }

        $this->assertSame((int) $arbol['banca2']->id, (int) $arbol['grupo']->fresh()->banca_id);
        $this->assertSame(1_000, (int) ContadorVenta::query()
            ->where('entidad_tipo', 'banca')
            ->where('entidad_id', $arbol['banca2']->id)
            ->where('juego_id', $juego->id)
            ->where('moneda', 'bs')
            ->value('acumulado_centavos'));
        $this->assertSame(0, (int) ContadorVenta::query()
            ->where('entidad_tipo', 'banca')
            ->where('entidad_id', $arbol['bancaSuper']->id)
            ->where('juego_id', $juego->id)
            ->where('moneda', 'bs')
            ->value('acumulado_centavos'));
    }

    private function limiteValor(string $tipo, int $entidadId, Juego $juego, string $campo, string $moneda = 'bs'): mixed
    {
        return JuegoLimite::query()
            ->where('juego_id', $juego->id)
            ->where('entidad_tipo', $tipo)
            ->where('entidad_id', $entidadId)
            ->where('moneda', $moneda)
            ->value($campo);
    }
}
