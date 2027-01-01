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
use Lotto\Kernel\Jerarquia\Domain\EntidadRef;
use Lotto\Kernel\Participaciones\Domain\Porcentaje;
use Tests\TestCase;

/**
 * Reglas de participación de ganancias: consulta escalada por el asignado de
 * la raíz, rechazo de hijos inactivos, detalle de 422 (máximo permitido y
 * nietos afectados) e historial con actor y motivo.
 */
final class ParticipacionReglasTest extends TestCase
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
            'moneda' => 'bs',
            'created_by' => $this->superUser()->id,
        ]);
    }

    public function test_consulta_de_raiz_no_super_reparte_desde_el_super_y_filtra_el_subarbol(): void
    {
        $superId = (int) $this->superUser()->operador->entidad->id;
        $master = Master::where('super_master_id', $superId)->firstOrFail();
        $banca = $this->banca();
        $grupo = $this->grupo();
        $agencia = $this->agencia();
        $taquilla = $this->taquilla();
        $taquilla->update(['agencia_id' => $agencia->id, 'active' => true]);

        // Master 100% del super; banca 10% del master; grupo 4% de la banca
        // (porcentajes relativos al padre).
        $this->asignar('super_master', $superId, 'master', (int) $master->id, 10_000);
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

        // La consulta asignada reparte desde el super_master y filtra el
        // subárbol pedido: de 600, la banca recibe 60 (10% del master) y
        // retiene 57.60 (el grupo se queda con 4% de la banca: 2.40).
        $filas = collect($response->json('distribucion'));

        $this->assertSame(57.6, (float) $filas->firstWhere('entidad.tipo', 'banca')['monto']);
        $this->assertSame(2.4, (float) $filas->firstWhere('entidad.tipo', 'grupo')['monto']);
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
        // Relativo al padre: master retiene 57.60 (su 10% de 600 menos lo
        // que pasa a banca: 4% de su monto), y el resto se escala en cadena.
        $this->assertSame(57.6, (float) $filas->firstWhere('entidad.tipo', 'master')['monto']);
        $this->assertSame(2.35, (float) $filas->firstWhere('entidad.tipo', 'banca')['monto']);
        $this->assertSame(0.05, (float) $filas->firstWhere('entidad.tipo', 'grupo')['monto']);
        $this->assertSame(0.0, (float) $filas->firstWhere('entidad.tipo', 'agencia')['monto']);
        $filaTaquilla = $filas->firstWhere('entidad.tipo', 'taquilla');
        $this->assertTrue($filaTaquilla === null || (float) $filaTaquilla['monto'] === 0.0);
    }

    public function test_asignar_a_hijo_inactivo_se_permite_y_no_recibe(): void
    {
        // Decisión vigente: el hijo inactivo puede tener porcentaje guardado;
        // simplemente no recibe monto en la distribución (queda en el padre).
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
            ->assertStatus(200);

        $this->assertSame(1_000, (int) Participacion::query()
            ->where('hijo_tipo', 'grupo')->where('hijo_id', $grupo->id)->whereNull('vigente_hasta')
            ->value('porcentaje_bps'));
    }

    public function test_asignar_no_cabe_lanza_excepcion_con_maximo_permitido_bps(): void
    {
        $banca = $this->banca();
        $grupo = $this->grupo();
        $master = Master::findOrFail($banca->master_id);

        $this->asignar('master', (int) $master->id, 'banca', (int) $banca->id, 5_000);

        // Semántica relativa: lo que no cabe es la suma de hijos directos
        // sobre el padre (un hermano ya ocupa el 50% del padre).
        $hermano = Grupo::factory()->create(['banca_id' => $banca->id, 'active' => true]);
        $this->asignar('banca', (int) $banca->id, 'grupo', (int) $hermano->id, 5_000);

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

        // Un hermano ya ocupó el 50% del padre: pedir 60% desborda el 100%
        // relativo y el máximo disponible es 5_000 bps.
        $hermano = Grupo::factory()->create(['banca_id' => $banca->id, 'active' => true]);
        $this->asignar('banca', (int) $banca->id, 'grupo', (int) $hermano->id, 5_000);

        $this->actingAs($this->bancaUser(), 'sanctum')
            ->putJson('/api/v1/participaciones/grupo/'.$grupo->id, [
                'porcentaje' => 60,
                'reason_code' => 'business_decision',
            ])
            ->assertStatus(422)
            ->assertJsonPath('maximo_permitido_bps', 5_000);

        $this->assertSame(0, Participacion::query()->where('hijo_tipo', 'grupo')->where('hijo_id', $grupo->id)->count());
    }

    public function test_bajar_al_padre_no_reescribe_los_porcentajes_de_los_nietos(): void
    {
        // Semántica relativa vigente: bajar el porcentaje de un hijo no
        // reescribe los de sus hijos; el subárbol se escala al cambiar el
        // ancestro (los porcentajes de la agencia quedan intactos).
        $banca = $this->banca();
        $grupo = $this->grupo();
        $agencia = $this->agencia();
        $master = Master::findOrFail($banca->master_id);

        $this->asignar('master', (int) $master->id, 'banca', (int) $banca->id, 10_000);
        $this->asignar('banca', (int) $banca->id, 'grupo', (int) $grupo->id, 2_000);
        $this->asignar('grupo', (int) $grupo->id, 'agencia', (int) $agencia->id, 1_000);

        $servicio = app(ParticipacionService::class);
        $servicio->asignar(
            new EntidadRef('banca', (int) $banca->id),
            new EntidadRef('grupo', (int) $grupo->id),
            null,
            Porcentaje::desdePorcentaje(5),
            (int) $this->bancaUser()->id,
        );

        $this->assertSame(500, (int) Participacion::query()
            ->where('padre_tipo', 'banca')->where('hijo_tipo', 'grupo')->where('hijo_id', $grupo->id)
            ->whereNull('vigente_hasta')->value('porcentaje_bps'));
        $this->assertSame(1_000, (int) Participacion::query()
            ->where('padre_tipo', 'grupo')->where('hijo_tipo', 'agencia')->where('hijo_id', $agencia->id)
            ->whereNull('vigente_hasta')->value('porcentaje_bps'));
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
