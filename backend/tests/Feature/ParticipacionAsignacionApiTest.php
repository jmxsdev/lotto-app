<?php

namespace Tests\Feature;

use App\Models\Agencia;
use App\Models\AuditEvent;
use App\Models\Banca;
use App\Models\Grupo;
use App\Models\Master;
use App\Models\Participacion;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * F3b-11 — asignación de participación desde el padre directo.
 *
 * - Solo el padre directo puede asignar.
 * - El cambio exige motivo y deja evidencia `participacion.updated`.
 * - Cada porcentaje es relativo al padre: la suma de hijos directos no
 *   supera el 100% de la participación del padre. Bajar a un hijo no
 *   reescribe los porcentajes de sus nietos; solo escala su monto.
 * - Bajo un padre sin participación efectiva se pueden guardar porcentajes
 *   latentes: no reciben monto hasta que un ancestro recupere participación.
 */
final class ParticipacionAsignacionApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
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

    public function test_asignacion_exige_motivo(): void
    {
        $banca = $this->banca();
        $this->asignar('master', (int) Master::findOrFail($banca->master_id)->id, 'banca', (int) $banca->id, 10_000);

        $this->actingAs($this->bancaUser(), 'sanctum')
            ->putJson('/api/v1/participaciones/grupo/'.$this->grupo()->id, [
                'porcentaje' => 10,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('reason_code');
    }

    public function test_padre_directo_asigna_y_audita(): void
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
            ->assertOk()
            ->assertJsonPath('asignado', '100.00');

        $event = AuditEvent::query()
            ->where('action', 'participacion.updated')
            ->latest('id')
            ->firstOrFail();

        $this->assertSame('grupo', $event->entity_type);
        $this->assertSame((int) $grupo->id, (int) $event->entity_id);
        $this->assertSame(1_000, (int) $event->after['porcentaje_bps']);
        $this->assertSame(0, (int) $event->before['porcentaje_bps']);
        $this->assertSame('business_decision', $event->reason_code);
    }

    public function test_no_padre_directo_recibe_403(): void
    {
        $banca = $this->banca();

        $master = User::where('email', 'master@lotto.com')->firstOrFail();

        $this->actingAs($master, 'sanctum')
            ->putJson('/api/v1/participaciones/grupo/'.$this->grupo()->id, [
                'porcentaje' => 10,
                'reason_code' => 'business_decision',
            ])
            ->assertStatus(403);
    }

    public function test_bajar_al_hijo_no_reescribe_los_porcentajes_de_sus_hijos(): void
    {
        $banca = $this->banca();
        $grupo = $this->grupo();
        $agencia = $this->agencia();
        $master = Master::findOrFail($banca->master_id);

        $this->asignar('master', (int) $master->id, 'banca', (int) $banca->id, 10_000);
        $this->asignar('banca', (int) $banca->id, 'grupo', (int) $grupo->id, 2_000);
        $this->asignar('grupo', (int) $grupo->id, 'agencia', (int) $agencia->id, 1_000);

        $this->actingAs($this->bancaUser(), 'sanctum')
            ->putJson('/api/v1/participaciones/grupo/'.$grupo->id, [
                'porcentaje' => 5,
                'reason_code' => 'business_decision',
            ])
            ->assertOk()
            ->assertJsonPath('asignado', '100.00');

        $this->assertSame(500, (int) Participacion::query()
            ->where('padre_tipo', 'banca')
            ->where('padre_id', $banca->id)
            ->where('hijo_tipo', 'grupo')
            ->where('hijo_id', $grupo->id)
            ->whereNull('vigente_hasta')
            ->value('porcentaje_bps'));
        $this->assertSame(1_000, (int) Participacion::query()
            ->where('padre_tipo', 'grupo')
            ->where('padre_id', $grupo->id)
            ->where('hijo_tipo', 'agencia')
            ->where('hijo_id', $agencia->id)
            ->whereNull('vigente_hasta')
            ->value('porcentaje_bps'));
    }

    public function test_suma_de_hijos_relativos_no_supera_el_cien_porciento_del_padre(): void
    {
        $banca = $this->banca();
        $grupo = $this->grupo();
        $master = Master::findOrFail($banca->master_id);
        $otroGrupo = Grupo::factory()->create(['banca_id' => $banca->id, 'active' => true]);

        $this->asignar('master', (int) $master->id, 'banca', (int) $banca->id, 10_000);
        $this->asignar('banca', (int) $banca->id, 'grupo', (int) $grupo->id, 8_000);

        $this->actingAs($this->bancaUser(), 'sanctum')
            ->putJson('/api/v1/participaciones/grupo/'.$otroGrupo->id, [
                'porcentaje' => 30,
                'reason_code' => 'business_decision',
            ])
            ->assertStatus(422)
            ->assertJsonPath('message', 'La suma de los hijos supera el 100% de la participación del padre.');
    }

    public function test_permite_asignacion_latente_bajo_un_padre_sin_participacion(): void
    {
        $banca = $this->banca();
        $masterUser = User::where('email', 'master@lotto.com')->firstOrFail();

        // Sin fila super_master -> master: la participación efectiva del
        // master es 0, pero puede guardar la configuración de la banca.
        $this->actingAs($masterUser, 'sanctum')
            ->putJson('/api/v1/participaciones/banca/'.$banca->id, [
                'porcentaje' => 30,
                'reason_code' => 'business_decision',
            ])
            ->assertOk()
            ->assertJsonPath('asignado', '0.00');

        $this->assertSame(3_000, (int) Participacion::query()
            ->where('hijo_tipo', 'banca')
            ->where('hijo_id', $banca->id)
            ->whereNull('vigente_hasta')
            ->value('porcentaje_bps'));
    }

    public function test_la_participacion_de_un_super_master_no_se_asigna_desde_otro_arbol(): void
    {
        $super = User::where('email', 'super@lotto.com')->firstOrFail();
        $superAjeno = $this->superEntityFor(User::factory()->withRole('super_master')->create([
            'email' => 'super-ajeno@lotto.com',
        ]));
        $propio = $super->operador->entidad;

        // Un super_master no tiene padre en el árbol: la vía responde el mismo
        // 422 para el actor ajeno y para el propio, sin mutar.
        $this->actingAs($super, 'sanctum')
            ->putJson('/api/v1/participaciones/super_master/'.$superAjeno->id, [
                'porcentaje' => 10,
                'reason_code' => 'business_decision',
            ])
            ->assertStatus(422)
            ->assertJsonPath('message', 'La entidad no tiene un padre en el árbol.');

        $this->actingAs($super, 'sanctum')
            ->putJson('/api/v1/participaciones/super_master/'.$propio->id, [
                'porcentaje' => 10,
                'reason_code' => 'business_decision',
            ])
            ->assertStatus(422)
            ->assertJsonPath('message', 'La entidad no tiene un padre en el árbol.');

        $this->assertDatabaseMissing('participaciones', [
            'hijo_tipo' => 'super_master',
            'hijo_id' => $superAjeno->id,
        ]);
        $this->assertDatabaseMissing('participaciones', [
            'hijo_tipo' => 'super_master',
            'hijo_id' => $propio->id,
        ]);
        $this->assertDatabaseMissing('audit_events', ['action' => 'participacion.updated']);
    }
}
