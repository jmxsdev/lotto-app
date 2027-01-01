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
 * Mover una entidad revalida su participación contra el disponible del nuevo
 * padre: rechaza con 422 (maximo_permitido_bps) si no cabe, re-parenta la
 * fila y audita si cabe; una entidad inactiva no se mueve.
 */
final class MovimientoParticipacionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    private function superSembrado(): User
    {
        return User::where('email', 'super@lotto.com')->firstOrFail();
    }

    /**
     * Dos masters, dos bancas y dos grupos del árbol del super sembrado.
     *
     * @return array{super: User, masterA: Master, masterB: Master, banca1: Banca, banca2: Banca, grupo1: Grupo, grupo2: Grupo}
     */
    private function arbol(): array
    {
        $super = $this->superSembrado();
        $entidad = $super->operador?->entidad;

        $masterA = Master::factory()->create(['super_master_id' => $entidad->id, 'code' => 'M-MOVA']);
        $masterB = Master::factory()->create(['super_master_id' => $entidad->id, 'code' => 'M-MOVB']);

        $banca1 = Banca::factory()->create(['master_id' => $masterA->id, 'active' => true, 'code' => 'MOVB1']);
        $banca2 = Banca::factory()->create(['master_id' => $masterB->id, 'active' => true, 'code' => 'MOVB2']);

        $grupo1 = Grupo::factory()->create(['banca_id' => $banca1->id, 'active' => true, 'code' => 'MOVG1']);
        $grupo2 = Grupo::factory()->create(['banca_id' => $banca2->id, 'active' => true, 'code' => 'MOVG2']);

        return compact('super', 'masterA', 'masterB', 'banca1', 'banca2', 'grupo1', 'grupo2');
    }

    private function participacion(string $padreTipo, int $padreId, string $hijoTipo, int $hijoId, int $bps): Participacion
    {
        return Participacion::create([
            'padre_tipo' => $padreTipo,
            'padre_id' => $padreId,
            'hijo_tipo' => $hijoTipo,
            'hijo_id' => $hijoId,
            'juego_id' => null,
            'porcentaje_bps' => $bps,
            'vigente_desde' => now(),
        ]);
    }

    private function filaVigente(string $hijoTipo, int $hijoId): ?Participacion
    {
        return Participacion::query()
            ->where('hijo_tipo', $hijoTipo)
            ->where('hijo_id', $hijoId)
            ->whereNull('vigente_hasta')
            ->first();
    }

    // ==================================================
    // Movimiento de grupo (cambio de banca_id)
    // ==================================================

    public function test_mover_grupo_a_banca_sin_disponible_es_422_con_maximo_permitido(): void
    {
        $a = $this->arbol();

        $this->participacion('master', $a['masterA']->id, 'banca', $a['banca1']->id, 1000);
        $this->participacion('banca', $a['banca1']->id, 'grupo', $a['grupo1']->id, 500);
        // La banca 2 ya reparte 9600 bps a su grupo 2: el disponible del nuevo
        // padre es 100% - 9600 = 400 bps y los 500 del grupo 1 no caben.
        $this->participacion('banca', $a['banca2']->id, 'grupo', $a['grupo2']->id, 9600);

        $this->actingAs($a['super'], 'sanctum')
            ->putJson('/api/v1/grupos/'.$a['grupo1']->id, [
                'name' => 'Nombre Que Debe Revertir',
                'banca_id' => $a['banca2']->id,
                'reason_code' => 'business_decision',
            ])
            ->assertStatus(422)
            ->assertJsonPath('maximo_permitido_bps', 400)
            ->assertJsonPath('hijos_afectados.0.porcentaje_bps_actual', 500);

        // Misma transacción: ni el move ni el rename persisten.
        $this->assertSame($a['banca1']->id, $a['grupo1']->fresh()->banca_id);
        $this->assertNotSame('Nombre Que Debe Revertir', $a['grupo1']->fresh()->name);

        $fila = $this->filaVigente('grupo', $a['grupo1']->id);
        $this->assertSame('banca', $fila->padre_tipo);
        $this->assertSame($a['banca1']->id, (int) $fila->padre_id);
    }

    public function test_mover_grupo_con_disponible_reparenta_y_audita(): void
    {
        $a = $this->arbol();

        $this->participacion('master', $a['masterA']->id, 'banca', $a['banca1']->id, 1000);
        $this->participacion('banca', $a['banca1']->id, 'grupo', $a['grupo1']->id, 500);
        $this->participacion('master', $a['masterB']->id, 'banca', $a['banca2']->id, 1000);

        $this->actingAs($a['super'], 'sanctum')
            ->putJson('/api/v1/grupos/'.$a['grupo1']->id, [
                'banca_id' => $a['banca2']->id,
                'reason_code' => 'business_decision',
                'reason_text' => 'Reorganización del árbol',
            ])
            ->assertStatus(200)
            ->assertJsonPath('banca_id', $a['banca2']->id);

        $fila = $this->filaVigente('grupo', $a['grupo1']->id);
        $this->assertSame('banca', $fila->padre_tipo);
        $this->assertSame($a['banca2']->id, (int) $fila->padre_id);
        $this->assertSame(500, (int) $fila->porcentaje_bps);

        $evento = AuditEvent::where('action', 'participacion.updated')
            ->where('entity_type', 'grupo')
            ->where('entity_id', $a['grupo1']->id)
            ->latest('id')
            ->firstOrFail();

        $this->assertSame($a['banca1']->id, $evento->before['padre']['id']);
        $this->assertSame($a['banca2']->id, $evento->after['padre']['id']);
        $this->assertSame(500, $evento->before['porcentaje_bps']);
        $this->assertSame(500, $evento->after['porcentaje_bps']);
        $this->assertSame('business_decision', $evento->reason_code);
        $this->assertSame('Reorganización del árbol', $evento->reason_text);
    }

    public function test_mover_grupo_inactivo_es_422(): void
    {
        $a = $this->arbol();

        $this->participacion('master', $a['masterA']->id, 'banca', $a['banca1']->id, 1000);
        $this->participacion('banca', $a['banca1']->id, 'grupo', $a['grupo1']->id, 500);
        $this->participacion('master', $a['masterB']->id, 'banca', $a['banca2']->id, 1000);

        $a['grupo1']->update(['active' => false]);

        $this->actingAs($a['super'], 'sanctum')
            ->putJson('/api/v1/grupos/'.$a['grupo1']->id, [
                'banca_id' => $a['banca2']->id,
                'reason_code' => 'business_decision',
            ])
            ->assertStatus(422);

        $this->assertSame($a['banca1']->id, $a['grupo1']->fresh()->banca_id);
    }

    // ==================================================
    // Movimiento de banca (cambio de master_id)
    // ==================================================

    public function test_mover_banca_a_master_sin_disponible_es_422(): void
    {
        $a = $this->arbol();
        $sm = (int) $a['super']->operador?->entidad_id;

        $this->participacion('super_master', $sm, 'master', $a['masterA']->id, 1000);
        $this->participacion('super_master', $sm, 'master', $a['masterB']->id, 1000);
        $this->participacion('master', $a['masterA']->id, 'banca', $a['banca1']->id, 500);
        // El master B ya reparte 9600 bps a la banca 2: disponible = 400 bps.
        $this->participacion('master', $a['masterB']->id, 'banca', $a['banca2']->id, 9600);

        $this->actingAs($a['super'], 'sanctum')
            ->putJson('/api/v1/bancas/'.$a['banca1']->id, [
                'master_id' => $a['masterB']->id,
                'reason_code' => 'business_decision',
            ])
            ->assertStatus(422)
            ->assertJsonPath('maximo_permitido_bps', 400);

        $this->assertSame($a['masterA']->id, $a['banca1']->fresh()->master_id);
    }

    public function test_mover_banca_con_disponible_reparenta_y_audita(): void
    {
        $a = $this->arbol();
        $sm = (int) $a['super']->operador?->entidad_id;

        $this->participacion('super_master', $sm, 'master', $a['masterA']->id, 1000);
        $this->participacion('super_master', $sm, 'master', $a['masterB']->id, 2000);
        $this->participacion('master', $a['masterA']->id, 'banca', $a['banca1']->id, 500);
        $this->participacion('master', $a['masterB']->id, 'banca', $a['banca2']->id, 1000);

        $this->actingAs($a['super'], 'sanctum')
            ->putJson('/api/v1/bancas/'.$a['banca1']->id, [
                'master_id' => $a['masterB']->id,
                'reason_code' => 'business_decision',
            ])
            ->assertStatus(200)
            ->assertJsonPath('master_id', $a['masterB']->id);

        $fila = $this->filaVigente('banca', $a['banca1']->id);
        $this->assertSame('master', $fila->padre_tipo);
        $this->assertSame($a['masterB']->id, (int) $fila->padre_id);

        $evento = AuditEvent::where('action', 'participacion.updated')
            ->where('entity_type', 'banca')
            ->where('entity_id', $a['banca1']->id)
            ->latest('id')
            ->firstOrFail();

        $this->assertSame($a['masterA']->id, $evento->before['padre']['id']);
        $this->assertSame($a['masterB']->id, $evento->after['padre']['id']);
        $this->assertSame(500, $evento->before['porcentaje_bps']);
        $this->assertSame(500, $evento->after['porcentaje_bps']);
        $this->assertSame('business_decision', $evento->reason_code);
    }

    public function test_mover_banca_inactiva_es_422(): void
    {
        $a = $this->arbol();
        $sm = (int) $a['super']->operador?->entidad_id;

        $this->participacion('super_master', $sm, 'master', $a['masterA']->id, 1000);
        $this->participacion('super_master', $sm, 'master', $a['masterB']->id, 2000);
        $this->participacion('master', $a['masterA']->id, 'banca', $a['banca1']->id, 500);
        $this->participacion('master', $a['masterB']->id, 'banca', $a['banca2']->id, 1000);

        $a['banca1']->update(['active' => false]);

        $this->actingAs($a['super'], 'sanctum')
            ->putJson('/api/v1/bancas/'.$a['banca1']->id, [
                'master_id' => $a['masterB']->id,
                'reason_code' => 'business_decision',
            ])
            ->assertStatus(422);

        $this->assertSame($a['masterA']->id, $a['banca1']->fresh()->master_id);
    }

    // ==================================================
    // Movimiento de agencia (cambio de grupo_id)
    // ==================================================

    public function test_mover_agencia_a_grupo_sin_disponible_es_422(): void
    {
        $a = $this->arbol();

        $this->participacion('master', $a['masterA']->id, 'banca', $a['banca1']->id, 1000);
        $this->participacion('banca', $a['banca1']->id, 'grupo', $a['grupo1']->id, 800);

        $agencia = $this->agenciaDe($a['grupo1']);

        $this->participacion('grupo', $a['grupo1']->id, 'agencia', $agencia->id, 600);

        // El grupo 2 ya reparte 9500 bps a otra agencia: disponible = 500 bps.
        $otraAgencia = $this->agenciaDe($a['grupo2']);
        $this->participacion('grupo', $a['grupo2']->id, 'agencia', $otraAgencia->id, 9500);

        $this->actingAs($a['super'], 'sanctum')
            ->putJson('/api/v1/agencias/'.$agencia->id, [
                'grupo_id' => $a['grupo2']->id,
                'reason_code' => 'business_decision',
            ])
            ->assertStatus(422)
            ->assertJsonPath('maximo_permitido_bps', 500);

        $this->assertSame($a['grupo1']->id, $agencia->fresh()->grupo_id);
    }

    public function test_mover_agencia_con_disponible_reparenta_y_audita(): void
    {
        $a = $this->arbol();
        $agencia = $this->agenciaDe($a['grupo1']);

        $this->participacion('master', $a['masterA']->id, 'banca', $a['banca1']->id, 1000);
        $this->participacion('banca', $a['banca1']->id, 'grupo', $a['grupo1']->id, 800);
        $this->participacion('grupo', $a['grupo1']->id, 'agencia', $agencia->id, 600);

        $this->participacion('master', $a['masterB']->id, 'banca', $a['banca2']->id, 1000);
        $this->participacion('banca', $a['banca2']->id, 'grupo', $a['grupo2']->id, 900);

        $this->actingAs($a['super'], 'sanctum')
            ->putJson('/api/v1/agencias/'.$agencia->id, [
                'grupo_id' => $a['grupo2']->id,
                'reason_code' => 'business_decision',
            ])
            ->assertStatus(200)
            ->assertJsonPath('grupo_id', $a['grupo2']->id);

        $fila = $this->filaVigente('agencia', $agencia->id);
        $this->assertSame('grupo', $fila->padre_tipo);
        $this->assertSame($a['grupo2']->id, (int) $fila->padre_id);

        $evento = AuditEvent::where('action', 'participacion.updated')
            ->where('entity_type', 'agencia')
            ->where('entity_id', $agencia->id)
            ->latest('id')
            ->firstOrFail();

        $this->assertSame($a['grupo1']->id, $evento->before['padre']['id']);
        $this->assertSame($a['grupo2']->id, $evento->after['padre']['id']);
        $this->assertSame(600, $evento->before['porcentaje_bps']);
        $this->assertSame(600, $evento->after['porcentaje_bps']);
        $this->assertSame('business_decision', $evento->reason_code);
    }

    public function test_mover_agencia_inactiva_es_422(): void
    {
        $a = $this->arbol();
        $agencia = $this->agenciaDe($a['grupo1']);
        $agencia->update(['active' => false]);

        $this->participacion('master', $a['masterA']->id, 'banca', $a['banca1']->id, 1000);
        $this->participacion('banca', $a['banca1']->id, 'grupo', $a['grupo1']->id, 800);
        $this->participacion('grupo', $a['grupo1']->id, 'agencia', $agencia->id, 600);
        $this->participacion('master', $a['masterB']->id, 'banca', $a['banca2']->id, 1000);
        $this->participacion('banca', $a['banca2']->id, 'grupo', $a['grupo2']->id, 900);

        $this->actingAs($a['super'], 'sanctum')
            ->putJson('/api/v1/agencias/'.$agencia->id, [
                'grupo_id' => $a['grupo2']->id,
                'reason_code' => 'business_decision',
            ])
            ->assertStatus(422);

        $this->assertSame($a['grupo1']->id, $agencia->fresh()->grupo_id);
    }

    // --- fixtures ---

    private function agenciaDe(Grupo $grupo): Agencia
    {
        return Agencia::factory()->create([
            'grupo_id' => $grupo->id,
            'active' => true,
            'code' => 'MOVA-'.$grupo->id,
        ]);
    }
}
