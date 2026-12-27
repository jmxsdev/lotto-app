<?php

namespace Tests\Feature;

use App\Models\Agencia;
use App\Models\Banca;
use App\Models\Grupo;
use App\Models\Taquilla;
use App\Models\User;
use App\Services\ActivacionEfectivaService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Marca de desactivación por ancestro.
 *
 * Al desactivar una entidad se sella en su subárbol el origen del corte; al
 * reactivarla se limpia esa marca dondequiera que esté. El flag propio de cada
 * descendiente nunca se escribe: el activo efectivo sigue resolviéndose en
 * runtime con la cadena de flags propios.
 */
final class MarcaDesactivacionAncestroTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    private function master(): User
    {
        $master = User::where('email', 'master@lotto.com')->first();
        $master->assignRole('master');

        return $master;
    }

    /**
     * Árbol banca → grupo → agencia → taquilla (con local), más una taquilla
     * de otro local del mismo grupo cuando se pide.
     *
     * @param  array<string, array<string, mixed>>  $overrides
     * @return array{banca: Banca, grupo: Grupo, agencia: Agencia, taquilla: Taquilla, taquillaOtroLocal: ?Taquilla}
     */
    private function crearArbol(array $overrides = [], bool $conOtraAgencia = false): array
    {
        $master = $this->master();

        $banca = Banca::factory()->create(array_merge([
            'master_id' => $this->masterEntityFor($master)->id,
            'active' => true,
        ], $overrides['banca'] ?? []));

        $grupo = Grupo::factory()->create(array_merge([
            'banca_id' => $banca->id,
            'active' => true,
        ], $overrides['grupo'] ?? []));

        $agencia = Agencia::factory()->create(array_merge([
            'grupo_id' => $grupo->id,
            'active' => true,
        ], $overrides['agencia'] ?? []));

        $taquilla = Taquilla::factory()->create(array_merge([
            'grupo_id' => $grupo->id,
            'agencia_id' => $agencia->id,
            'active' => true,
        ], $overrides['taquilla'] ?? []));

        $taquillaOtroLocal = null;

        if ($conOtraAgencia) {
            $otraAgencia = Agencia::factory()->create([
                'grupo_id' => $grupo->id,
                'active' => true,
            ]);
            $taquillaOtroLocal = Taquilla::factory()->create([
                'grupo_id' => $grupo->id,
                'agencia_id' => $otraAgencia->id,
                'active' => true,
            ]);
        }

        return [
            'banca' => $banca,
            'grupo' => $grupo,
            'agencia' => $agencia,
            'taquilla' => $taquilla,
            'taquillaOtroLocal' => $taquillaOtroLocal,
        ];
    }

    private function alternar(string $ruta): TestResponse
    {
        return $this->actingAs($this->master(), 'sanctum')
            ->patchJson($ruta, ['reason_code' => 'business_decision']);
    }

    private function assertMarca(string $tabla, int $id, string $tipo, int $origenId): void
    {
        $this->assertDatabaseHas($tabla, [
            'id' => $id,
            'desactivado_por_tipo' => $tipo,
            'desactivado_por_id' => $origenId,
        ]);
    }

    private function assertSinMarca(string $tabla, int $id): void
    {
        $this->assertDatabaseHas($tabla, [
            'id' => $id,
            'desactivado_por_tipo' => null,
            'desactivado_por_id' => null,
        ]);
    }

    private function assertEstadoEfectivo(Taquilla $taquilla, bool $activa, ?string $causa): void
    {
        $estado = app(ActivacionEfectivaService::class)->estadoTaquilla($taquilla->fresh());

        $this->assertSame(['active' => $activa, 'causa' => $causa], $estado);
    }

    /**
     * @return array<string, mixed>
     */
    private function contextoDelUltimoEvento(string $accion, int $entidadId): array
    {
        $evento = DB::table('audit_events')
            ->where('action', $accion)
            ->where('entity_id', $entidadId)
            ->orderByDesc('id')
            ->first();

        $this->assertNotNull($evento, "No se registró el evento de auditoría {$accion}.");

        return json_decode((string) $evento->context, true, 512, JSON_THROW_ON_ERROR);
    }

    public function test_desactivar_banca_sella_su_subarbol_y_reactivarla_limpia_las_marcas(): void
    {
        ['banca' => $banca, 'grupo' => $grupo, 'agencia' => $agencia, 'taquilla' => $taquilla] = $this->crearArbol();

        $this->alternar("/api/v1/bancas/{$banca->id}/toggle")
            ->assertStatus(200)
            ->assertJsonPath('active', false);

        $this->assertMarca('grupos', $grupo->id, 'banca', $banca->id);
        $this->assertMarca('agencias', $agencia->id, 'banca', $banca->id);
        $this->assertMarca('taquillas', $taquilla->id, 'banca', $banca->id);

        // El flag propio de cada descendiente queda intacto.
        $this->assertDatabaseHas('grupos', ['id' => $grupo->id, 'active' => true]);
        $this->assertDatabaseHas('agencias', ['id' => $agencia->id, 'active' => true]);
        $this->assertDatabaseHas('taquillas', ['id' => $taquilla->id, 'active' => true]);

        $this->assertEstadoEfectivo($taquilla, false, 'banca');

        $this->alternar("/api/v1/bancas/{$banca->id}/toggle")
            ->assertStatus(200)
            ->assertJsonPath('active', true);

        $this->assertSinMarca('grupos', $grupo->id);
        $this->assertSinMarca('agencias', $agencia->id);
        $this->assertSinMarca('taquillas', $taquilla->id);

        $this->assertDatabaseHas('grupos', ['id' => $grupo->id, 'active' => true]);
        $this->assertDatabaseHas('agencias', ['id' => $agencia->id, 'active' => true]);
        $this->assertDatabaseHas('taquillas', ['id' => $taquilla->id, 'active' => true]);

        $this->assertEstadoEfectivo($taquilla, true, null);
    }

    public function test_descendiente_inactivo_por_decision_propia_no_revive_al_reactivar_el_ancestro(): void
    {
        ['grupo' => $grupo, 'taquilla' => $taquilla] = $this->crearArbol([
            'taquilla' => ['active' => false],
        ]);

        $this->alternar("/api/v1/grupos/{$grupo->id}/toggle")->assertStatus(200);

        $this->assertMarca('taquillas', $taquilla->id, 'grupo', $grupo->id);
        $this->assertDatabaseHas('taquillas', ['id' => $taquilla->id, 'active' => false]);

        $this->alternar("/api/v1/grupos/{$grupo->id}/toggle")->assertStatus(200);

        $this->assertSinMarca('taquillas', $taquilla->id);
        $this->assertDatabaseHas('taquillas', ['id' => $taquilla->id, 'active' => false]);
        $this->assertEstadoEfectivo($taquilla, false, 'taquilla');
    }

    public function test_doble_motivo_en_orden_inverso_exige_la_reactivacion_propia(): void
    {
        ['grupo' => $grupo, 'taquilla' => $taquilla] = $this->crearArbol();

        $this->alternar("/api/v1/grupos/{$grupo->id}/toggle")->assertStatus(200);
        $this->assertMarca('taquillas', $taquilla->id, 'grupo', $grupo->id);

        // El toggle propio con ancestro inactivo solo invierte su flag.
        $this->alternar("/api/v1/taquillas/{$taquilla->id}/toggle")
            ->assertStatus(200)
            ->assertJsonPath('active', false);

        $this->assertDatabaseHas('taquillas', ['id' => $taquilla->id, 'active' => false]);
        $this->assertMarca('taquillas', $taquilla->id, 'grupo', $grupo->id);

        $this->alternar("/api/v1/grupos/{$grupo->id}/toggle")->assertStatus(200);

        $this->assertSinMarca('taquillas', $taquilla->id);
        $this->assertDatabaseHas('taquillas', ['id' => $taquilla->id, 'active' => false]);
        $this->assertEstadoEfectivo($taquilla, false, 'taquilla');

        $this->alternar("/api/v1/taquillas/{$taquilla->id}/toggle")
            ->assertStatus(200)
            ->assertJsonPath('active', true);

        $this->assertEstadoEfectivo($taquilla, true, null);
    }

    public function test_grupo_desactivado_bajo_banca_inactiva_conserva_su_marca_de_banca(): void
    {
        ['banca' => $banca, 'grupo' => $grupo, 'agencia' => $agencia, 'taquilla' => $taquilla] = $this->crearArbol();

        $this->alternar("/api/v1/bancas/{$banca->id}/toggle")->assertStatus(200);

        $this->assertMarca('grupos', $grupo->id, 'banca', $banca->id);
        $this->assertMarca('agencias', $agencia->id, 'banca', $banca->id);
        $this->assertMarca('taquillas', $taquilla->id, 'banca', $banca->id);

        $this->alternar("/api/v1/grupos/{$grupo->id}/toggle")->assertStatus(200);

        $this->assertDatabaseHas('grupos', ['id' => $grupo->id, 'active' => false]);
        // El toggle propio del grupo no altera su marca ni pisa las de su subárbol.
        $this->assertMarca('grupos', $grupo->id, 'banca', $banca->id);
        $this->assertMarca('agencias', $agencia->id, 'banca', $banca->id);
        $this->assertMarca('taquillas', $taquilla->id, 'banca', $banca->id);

        $this->alternar("/api/v1/bancas/{$banca->id}/toggle")->assertStatus(200);

        $this->assertSinMarca('grupos', $grupo->id);
        $this->assertSinMarca('agencias', $agencia->id);
        $this->assertSinMarca('taquillas', $taquilla->id);
        $this->assertDatabaseHas('grupos', ['id' => $grupo->id, 'active' => false]);
        $this->assertEstadoEfectivo($taquilla, false, 'grupo');

        $this->alternar("/api/v1/grupos/{$grupo->id}/toggle")->assertStatus(200);

        $this->assertEstadoEfectivo($taquilla, true, null);
    }

    public function test_ancestro_posterior_no_pisa_la_marca_de_otro_ancestro(): void
    {
        ['banca' => $banca, 'grupo' => $grupo, 'agencia' => $agencia, 'taquilla' => $taquilla] = $this->crearArbol();

        $this->alternar("/api/v1/grupos/{$grupo->id}/toggle")->assertStatus(200);

        $this->assertMarca('agencias', $agencia->id, 'grupo', $grupo->id);
        $this->assertMarca('taquillas', $taquilla->id, 'grupo', $grupo->id);

        $this->alternar("/api/v1/bancas/{$banca->id}/toggle")->assertStatus(200);

        $this->assertMarca('grupos', $grupo->id, 'banca', $banca->id);
        $this->assertMarca('agencias', $agencia->id, 'grupo', $grupo->id);
        $this->assertMarca('taquillas', $taquilla->id, 'grupo', $grupo->id);

        $this->alternar("/api/v1/bancas/{$banca->id}/toggle")->assertStatus(200);

        $this->assertSinMarca('grupos', $grupo->id);
        $this->assertMarca('agencias', $agencia->id, 'grupo', $grupo->id);
        $this->assertMarca('taquillas', $taquilla->id, 'grupo', $grupo->id);
        $this->assertEstadoEfectivo($taquilla, false, 'grupo');

        $this->alternar("/api/v1/grupos/{$grupo->id}/toggle")->assertStatus(200);

        $this->assertSinMarca('agencias', $agencia->id);
        $this->assertSinMarca('taquillas', $taquilla->id);
        $this->assertEstadoEfectivo($taquilla, true, null);
    }

    public function test_desactivar_agencia_solo_marca_sus_taquillas(): void
    {
        [
            'grupo' => $grupo,
            'agencia' => $agencia,
            'taquilla' => $taquilla,
            'taquillaOtroLocal' => $taquillaOtroLocal,
        ] = $this->crearArbol([], true);

        $this->alternar("/api/v1/agencias/{$agencia->id}/toggle")
            ->assertStatus(200)
            ->assertJsonPath('active', false);

        $this->assertMarca('taquillas', $taquilla->id, 'agencia', $agencia->id);
        $this->assertSinMarca('taquillas', $taquillaOtroLocal->id);
        $this->assertSinMarca('grupos', $grupo->id);

        $this->assertDatabaseHas('taquillas', ['id' => $taquilla->id, 'active' => true]);
        $this->assertEstadoEfectivo($taquilla, false, 'agencia');
        $this->assertEstadoEfectivo($taquillaOtroLocal, true, null);

        $this->alternar("/api/v1/agencias/{$agencia->id}/toggle")
            ->assertStatus(200)
            ->assertJsonPath('active', true);

        $this->assertSinMarca('taquillas', $taquilla->id);
        $this->assertEstadoEfectivo($taquilla, true, null);
    }

    public function test_auditoria_del_toggle_registra_el_origen_y_los_conteos(): void
    {
        ['banca' => $banca] = $this->crearArbol();

        $this->alternar("/api/v1/bancas/{$banca->id}/toggle")->assertStatus(200);

        $contexto = $this->contextoDelUltimoEvento('banca.toggled', $banca->id);

        $this->assertSame('banca', $contexto['desactivado_por_tipo']);
        $this->assertSame($banca->id, $contexto['desactivado_por_id']);
        $this->assertSame(3, $contexto['marcas_aplicadas']);
        $this->assertArrayNotHasKey('marcas_limpiadas', $contexto);

        // Ningún descendiente genera evento de toggle propio.
        $this->assertSame(0, DB::table('audit_events')
            ->whereIn('action', ['grupo.toggled', 'agencia.toggled', 'taquilla.toggled'])
            ->count());

        $this->alternar("/api/v1/bancas/{$banca->id}/toggle")->assertStatus(200);

        $contexto = $this->contextoDelUltimoEvento('banca.toggled', $banca->id);

        $this->assertSame('banca', $contexto['desactivado_por_tipo']);
        $this->assertSame($banca->id, $contexto['desactivado_por_id']);
        $this->assertSame(3, $contexto['marcas_limpiadas']);
        $this->assertArrayNotHasKey('marcas_aplicadas', $contexto);
    }

    public function test_toggle_con_motivo_invalido_no_cambia_flag_ni_marcas(): void
    {
        ['banca' => $banca, 'grupo' => $grupo, 'agencia' => $agencia, 'taquilla' => $taquilla] = $this->crearArbol();

        $this->actingAs($this->master(), 'sanctum')
            ->patchJson("/api/v1/bancas/{$banca->id}/toggle", ['reason_code' => 'motivo_inexistente'])
            ->assertStatus(422);

        $this->assertDatabaseHas('bancas', ['id' => $banca->id, 'active' => true]);
        $this->assertSinMarca('grupos', $grupo->id);
        $this->assertSinMarca('agencias', $agencia->id);
        $this->assertSinMarca('taquillas', $taquilla->id);
        $this->assertSame(0, DB::table('audit_events')->where('action', 'banca.toggled')->count());
    }
}
