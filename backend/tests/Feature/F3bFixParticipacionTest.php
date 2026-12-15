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
use App\Services\ParticipacionAsignacionInvalida;
use App\Services\ParticipacionService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Lotto\Kernel\Participaciones\Domain\EntidadRef;
use Lotto\Kernel\Participaciones\Domain\Porcentaje;
use Tests\TestCase;

/**
 * Remediación F3b (S7) — participación de ganancias.
 *
 * - La consulta de una raíz no-super escala el monto por asignado/10000.
 * - La raíz super_master conserva exactamente la distribución actual.
 * - Un hijo inactivo no puede recibir asignación (422).
 * - El rechazo de suma cero lleva `maximo_permitido_bps`; el de nietos,
 *   `hijos_afectados`.
 * - El historial incluye actor, motivo y porcentaje anterior.
 */
final class F3bFixParticipacionTest extends TestCase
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

    private function bancaUser(): User
    {
        return User::where('email', 'banca@lotto.com')->firstOrFail();
    }

    private function banca(): Banca
    {
        return Banca::where('code', 'BT001')->firstOrFail();
    }

    private function grupo(): Grupo
    {
        return Grupo::where('code', 'GT001')->firstOrFail();
    }

    private function agencia(): Agencia
    {
        return Agencia::where('code', 'LT001')->firstOrFail();
    }

    private function taquilla(): Taquilla
    {
        return Taquilla::where('code', 'TT001')->firstOrFail();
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

    private function crearVentaConPremio(Taquilla $taquilla, int $venta, int $premio): void
    {
        $apuesta = Apuesta::create([
            'taquilla_id' => $taquilla->id,
            'juego_id' => $this->juegoId(),
            'combinacion' => ['animal' => 'Perro'],
            'amount_bs' => $venta,
            'amount_usd' => 0,
            'exchange_rate_applied' => 36.50,
            'total_bs_equivalent' => $venta,
            'estado' => 'pendiente',
            'fecha_hora' => '2026-01-15 10:00:00',
            'sorteo_hora' => '2026-01-15 13:00:00',
        ]);

        DetalleApuesta::create([
            'apuesta_id' => $apuesta->id,
            'combinacion' => ['animal' => 'Perro'],
            'monto' => $venta,
            'premio_ganado' => $premio,
            'premio_ganado_usd' => null,
        ]);

        Pago::create([
            'taquilla_id' => $taquilla->id,
            'apuesta_id' => $apuesta->id,
            'amount_bs' => $premio,
            'amount_usd' => 0,
            'exchange_rate_applied' => 36.50,
            'tipo' => 'egreso',
            'concepto' => 'Premio',
            'created_by' => $this->superUser()->id,
        ]);
    }

    public function test_consulta_de_raiz_no_super_escala_el_monto_por_el_bps_asignado(): void
    {
        $superId = (int) $this->superUser()->operador->entidad->id;
        $master = Master::where('super_master_id', $superId)->firstOrFail();
        $banca = $this->banca();
        $grupo = $this->grupo();
        $agencia = $this->agencia();
        $taquilla = $this->taquilla();
        $taquilla->update(['agencia_id' => $agencia->id, 'active' => true]);

        // Banca 10% del sistema; grupo 40% del subtree de la banca.
        $this->asignar('master', (int) $master->id, 'banca', (int) $banca->id, 1_000);
        $this->asignar('banca', (int) $banca->id, 'grupo', (int) $grupo->id, 400);

        $this->crearVentaConPremio($taquilla, 1_000, 400);

        $response = $this->actingAs($this->superUser(), 'sanctum')->getJson(
            '/api/v1/participaciones/consulta?'
            .'tipo=banca&id='.$banca->id
            .'&desde=2026-01-01&hasta=2026-01-31'
            .'&moneda=bs&juego_id='.$this->juegoId(),
        );

        $response->assertOk()
            ->assertJsonPath('resumen.ganancia', '600.00');

        // 600 × 0.10 = 60 al subtree; la banca retiene 60% (36) y el grupo
        // recibe 40% (24). Sin el fix el subtree recibiría 600 (banca 360).
        $filas = collect($response->json('distribucion'));

        $this->assertSame(36.0, (float) $filas->firstWhere('entidad.tipo', 'banca')['monto']);
        $this->assertSame(24.0, (float) $filas->firstWhere('entidad.tipo', 'grupo')['monto']);
    }

    public function test_consulta_raiz_super_master_mantiene_la_distribucion_actual(): void
    {
        $superId = (int) $this->superUser()->operador->entidad->id;
        $master = Master::where('super_master_id', $superId)->firstOrFail();
        $banca = $this->banca();
        $grupo = $this->grupo();
        $agencia = $this->agencia();
        $taquilla = $this->taquilla();
        $taquilla->update(['agencia_id' => $agencia->id, 'active' => true]);

        $this->asignar('super_master', $superId, 'master', (int) $master->id, 1_000);
        $this->asignar('master', (int) $master->id, 'banca', (int) $banca->id, 400);
        $this->asignar('banca', (int) $banca->id, 'grupo', (int) $grupo->id, 200);
        $this->asignar('grupo', (int) $grupo->id, 'agencia', (int) $agencia->id, 100);
        $this->asignar('agencia', (int) $agencia->id, 'taquilla', (int) $taquilla->id, 50);

        $this->crearVentaConPremio($taquilla, 1_000, 400);

        $response = $this->actingAs($this->superUser(), 'sanctum')->getJson(
            '/api/v1/participaciones/consulta?'
            .'tipo=super_master&id='.$superId
            .'&desde=2026-01-01&hasta=2026-01-31'
            .'&moneda=bs&juego_id='.$this->juegoId(),
        );

        $response->assertOk();

        $filas = collect($response->json('distribucion'));

        $this->assertSame(540.0, (float) $filas->firstWhere('entidad.tipo', 'super_master')['monto']);
        $this->assertSame(36.0, (float) $filas->firstWhere('entidad.tipo', 'master')['monto']);
        $this->assertSame(12.0, (float) $filas->firstWhere('entidad.tipo', 'banca')['monto']);
        $this->assertSame(6.0, (float) $filas->firstWhere('entidad.tipo', 'grupo')['monto']);
        $this->assertSame(3.0, (float) $filas->firstWhere('entidad.tipo', 'agencia')['monto']);
        $this->assertSame(3.0, (float) $filas->firstWhere('entidad.tipo', 'taquilla')['monto']);
    }

    public function test_asignar_a_hijo_inactivo_se_rechaza_con_422(): void
    {
        $banca = $this->banca();
        $grupo = $this->grupo();
        $master = Master::findOrFail($banca->master_id);

        $this->asignar('master', (int) $master->id, 'banca', (int) $banca->id, 10_000);

        $grupo->update(['active' => false]);

        $this->actingAs($this->bancaUser(), 'sanctum')
            ->putJson('/api/v1/participaciones/grupo/'.$grupo->id, [
                'porcentaje' => 10,
                'reason_code' => 'business_decision',
            ])
            ->assertStatus(422)
            ->assertJsonPath('message', 'No se puede asignar participación a una entidad inactiva.');

        // El rechazo no deja filas ni cierra la vigencia del padre.
        $this->assertSame(0, Participacion::query()->where('hijo_tipo', 'grupo')->where('hijo_id', $grupo->id)->count());
        $this->assertSame(1, Participacion::query()->where('hijo_tipo', 'banca')->where('hijo_id', $banca->id)->whereNull('vigente_hasta')->count());
    }

    public function test_asignar_no_cabe_lanza_excepcion_con_maximo_permitido_bps(): void
    {
        $banca = $this->banca();
        $grupo = $this->grupo();
        $master = Master::findOrFail($banca->master_id);

        $this->asignar('master', (int) $master->id, 'banca', (int) $banca->id, 5_000);

        $servicio = app(ParticipacionService::class);

        try {
            $servicio->asignar(
                new EntidadRef('banca', (int) $banca->id),
                new EntidadRef('grupo', (int) $grupo->id),
                null,
                Porcentaje::desdePorcentaje(60),
                (int) $this->bancaUser()->id,
            );
            $this->fail('Se esperaba el rechazo de la asignación que no cabe.');
        } catch (ParticipacionAsignacionInvalida $e) {
            $this->assertSame(5_000, $e->maximoPermitidoBps);
            $this->assertSame([], $e->hijosAfectados);
        }
    }

    public function test_update_no_cabe_responde_422_con_maximo_permitido_bps(): void
    {
        $banca = $this->banca();
        $grupo = $this->grupo();
        $master = Master::findOrFail($banca->master_id);

        $this->asignar('master', (int) $master->id, 'banca', (int) $banca->id, 5_000);

        $this->actingAs($this->bancaUser(), 'sanctum')
            ->putJson('/api/v1/participaciones/grupo/'.$grupo->id, [
                'porcentaje' => 60,
                'reason_code' => 'business_decision',
            ])
            ->assertStatus(422)
            ->assertJsonPath('maximo_permitido_bps', 5_000);

        $this->assertSame(0, Participacion::query()->where('hijo_tipo', 'grupo')->where('hijo_id', $grupo->id)->count());
    }

    public function test_bajar_por_debajo_de_los_nietos_incluye_hijos_afectados(): void
    {
        $banca = $this->banca();
        $grupo = $this->grupo();
        $agencia = $this->agencia();
        $master = Master::findOrFail($banca->master_id);

        $this->asignar('master', (int) $master->id, 'banca', (int) $banca->id, 10_000);
        $this->asignar('banca', (int) $banca->id, 'grupo', (int) $grupo->id, 2_000);
        $this->asignar('grupo', (int) $grupo->id, 'agencia', (int) $agencia->id, 1_000);

        $servicio = app(ParticipacionService::class);

        try {
            $servicio->asignar(
                new EntidadRef('banca', (int) $banca->id),
                new EntidadRef('grupo', (int) $grupo->id),
                null,
                Porcentaje::desdePorcentaje(5),
                (int) $this->bancaUser()->id,
            );
            $this->fail('Se esperaba el rechazo por los nietos afectados.');
        } catch (ParticipacionAsignacionInvalida $e) {
            $this->assertNull($e->maximoPermitidoBps);
            $this->assertCount(1, $e->hijosAfectados);
            $this->assertSame('agencia', $e->hijosAfectados[0]['entidad']['tipo']);
            $this->assertSame((int) $agencia->id, $e->hijosAfectados[0]['entidad']['id']);
            $this->assertSame(1_000, $e->hijosAfectados[0]['porcentaje_bps']);
        }
    }

    public function test_historial_incluye_actor_motivo_y_porcentaje_anterior(): void
    {
        $banca = $this->banca();
        $grupo = $this->grupo();
        $master = Master::findOrFail($banca->master_id);

        $this->asignar('master', (int) $master->id, 'banca', (int) $banca->id, 10_000);

        $this->actingAs($this->bancaUser(), 'sanctum')
            ->putJson('/api/v1/participaciones/grupo/'.$grupo->id, [
                'porcentaje' => 10,
                'reason_code' => 'business_decision',
                'reason_text' => 'Reparto aprobado para el grupo',
            ])
            ->assertOk();

        $this->actingAs($this->bancaUser(), 'sanctum')
            ->putJson('/api/v1/participaciones/grupo/'.$grupo->id, [
                'porcentaje' => 15,
                'reason_code' => 'business_decision',
                'reason_text' => 'Ajuste de reparto',
            ])
            ->assertOk();

        $response = $this->actingAs($this->bancaUser(), 'sanctum')
            ->getJson('/api/v1/participaciones/grupo/'.$grupo->id.'/historial');

        $response->assertOk()
            ->assertJsonPath('data.0.porcentaje_bps', 1_500)
            ->assertJsonPath('data.0.porcentaje_anterior_bps', 1_000)
            ->assertJsonPath('data.0.reason_code', 'business_decision')
            ->assertJsonPath('data.0.reason_text', 'Ajuste de reparto')
            ->assertJsonPath('data.0.actor', $this->bancaUser()->name)
            ->assertJsonPath('data.1.porcentaje_bps', 1_000)
            ->assertJsonPath('data.1.porcentaje_anterior_bps', null);
    }
}
