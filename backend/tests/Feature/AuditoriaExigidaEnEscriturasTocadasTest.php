<?php

namespace Tests\Feature;

use App\Models\AuditEvent;
use App\Models\Banca;
use App\Models\Juego;
use App\Models\JuegoLimite;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\Concerns\EscenariosDeAlcanceGlobal;
use Tests\TestCase;

/**
 * Auditoría exigida en las escrituras que el alcance global abre.
 *
 * Lo que fija este pin: en el batch de límites, en el borrado de un límite y
 * en la edición de una entidad (banca, grupo, agencia, taquilla) no hay
 * commit sin fila de auditoría. Si la escritura de auditoría falla, o la
 * auditoría está deshabilitada, la mutación se revierte entera y el cliente
 * recibe el error propio del registrador (500), nunca un éxito silencioso.
 */
final class AuditoriaExigidaEnEscriturasTocadasTest extends TestCase
{
    use EscenariosDeAlcanceGlobal;
    use RefreshDatabase;

    private static bool $fallarAuditoria = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);

        AuditEvent::creating(static function (): void {
            if (self::$fallarAuditoria) {
                throw new RuntimeException('forced audit insert failure');
            }
        });
    }

    protected function tearDown(): void
    {
        self::$fallarAuditoria = false;
        config(['audit.enabled' => true]);

        parent::tearDown();
    }

    public function test_el_batch_de_limites_no_commitea_sin_fila_de_auditoria(): void
    {
        $principal = $this->principalDeSistema();
        $arbol = $this->arbol('batch-sin-auditoria');
        $juego = $this->juego();

        self::$fallarAuditoria = true;

        $this->actingAs($principal, 'sanctum')
            ->postJson('/api/v1/limites/batch', [
                'limites' => [
                    ['juego_id' => $juego->id, 'entidad_tipo' => 'banca', 'entidad_id' => $arbol['banca']->id, 'moneda' => 'bs', 'limite_maximo' => 500],
                ],
                'reason_code' => 'business_decision',
            ])
            ->assertStatus(500)
            ->assertJsonPath('message', 'No se pudo registrar la auditoría.');

        self::$fallarAuditoria = false;

        $this->assertSame(0, JuegoLimite::where('juego_id', $juego->id)->count());
        $this->assertSame(0, AuditEvent::where('action', 'game.limits_batch_updated')->count());
    }

    public function test_el_borrado_de_limite_no_commitea_sin_fila_de_auditoria(): void
    {
        $principal = $this->principalDeSistema();
        $arbol = $this->arbol('borrado-sin-auditoria');
        $limite = $this->limiteDe($this->juego(), $arbol['banca'], 'bs', 300);

        self::$fallarAuditoria = true;

        $this->actingAs($principal, 'sanctum')
            ->deleteJson('/api/v1/limites/'.$limite->id, ['reason_code' => 'business_decision'])
            ->assertStatus(500)
            ->assertJsonPath('message', 'No se pudo registrar la auditoría.');

        self::$fallarAuditoria = false;

        $this->assertDatabaseHas('juego_limites', ['id' => $limite->id]);
        $this->assertSame(0, AuditEvent::where('action', 'game.limit_deleted')->count());
    }

    public function test_la_edicion_de_banca_no_commitea_sin_fila_de_auditoria(): void
    {
        $this->assertEdicionSinCommit('banca', $this->arbol('edicion-banca'));
    }

    public function test_la_edicion_de_grupo_no_commitea_sin_fila_de_auditoria(): void
    {
        $this->assertEdicionSinCommit('grupo', $this->arbol('edicion-grupo'));
    }

    public function test_la_edicion_de_agencia_no_commitea_sin_fila_de_auditoria(): void
    {
        $this->assertEdicionSinCommit('agencia', $this->arbol('edicion-agencia'));
    }

    public function test_la_edicion_de_taquilla_no_commitea_sin_fila_de_auditoria(): void
    {
        $this->assertEdicionSinCommit('taquilla', $this->arbol('edicion-taquilla'));
    }

    public function test_la_auditoria_deshabilitada_no_deja_commit_en_limites(): void
    {
        $principal = $this->principalDeSistema();
        $arbol = $this->arbol('limites-sin-auditoria');
        $juego = $this->juego();
        $limite = $this->limiteDe($juego, $arbol['banca'], 'usd', 75);

        config(['audit.enabled' => false]);

        $this->actingAs($principal, 'sanctum')
            ->postJson('/api/v1/limites/batch', [
                'limites' => [
                    ['juego_id' => $juego->id, 'entidad_tipo' => 'banca', 'entidad_id' => $arbol['banca']->id, 'moneda' => 'bs', 'limite_maximo' => 500],
                ],
                'reason_code' => 'business_decision',
            ])
            ->assertStatus(500)
            ->assertJsonPath('message', 'No se pudo registrar la auditoría.');

        $this->assertSame(0, JuegoLimite::where('juego_id', $juego->id)->where('moneda', 'bs')->count());

        $this->actingAs($principal, 'sanctum')
            ->deleteJson('/api/v1/limites/'.$limite->id, ['reason_code' => 'business_decision'])
            ->assertStatus(500)
            ->assertJsonPath('message', 'No se pudo registrar la auditoría.');

        $this->assertDatabaseHas('juego_limites', ['id' => $limite->id]);
        $this->assertSame(0, AuditEvent::whereIn('action', ['game.limits_batch_updated', 'game.limit_deleted'])->count());
    }

    public function test_la_auditoria_deshabilitada_no_deja_commit_en_la_edicion_de_entidad(): void
    {
        $principal = $this->principalDeSistema();
        $arbol = $this->arbol('edicion-sin-auditoria');

        config(['audit.enabled' => false]);

        foreach (['banca', 'grupo', 'agencia', 'taquilla'] as $tipo) {
            $entidad = $arbol[$tipo];
            $nombreOriginal = $entidad->name;

            $this->actingAs($principal, 'sanctum')
                ->putJson("/api/v1/{$tipo}s/".$entidad->id, ['name' => 'Nombre que no debe persistir'])
                ->assertStatus(500)
                ->assertJsonPath('message', 'No se pudo registrar la auditoría.');

            $this->assertSame($nombreOriginal, $entidad->fresh()->name, "La edición de {$tipo} debe revertirse.");
            $this->assertSame(0, AuditEvent::where('action', "{$tipo}.updated")->count());
        }
    }

    /**
     * @param  array<string, mixed>  $arbol
     */
    private function assertEdicionSinCommit(string $tipo, array $arbol): void
    {
        $principal = $this->principalDeSistema();
        $entidad = $arbol[$tipo];
        $nombreOriginal = $entidad->name;

        self::$fallarAuditoria = true;

        $this->actingAs($principal, 'sanctum')
            ->putJson("/api/v1/{$tipo}s/".$entidad->id, ['name' => 'Nombre que no debe persistir'])
            ->assertStatus(500)
            ->assertJsonPath('message', 'No se pudo registrar la auditoría.');

        self::$fallarAuditoria = false;

        $this->assertSame($nombreOriginal, $entidad->fresh()->name);
        $this->assertSame(0, AuditEvent::where('action', "{$tipo}.updated")->count());
    }

    private function juego(): Juego
    {
        return Juego::create([
            'name' => 'Juego con auditoría exigida',
            'slug' => 'juego-con-auditoria-exigida',
            'type' => 'animalitos',
            'active' => true,
        ]);
    }

    private function limiteDe(Juego $juego, Banca $banca, string $moneda, float $limiteMaximo): JuegoLimite
    {
        return JuegoLimite::create([
            'juego_id' => $juego->id,
            'entidad_tipo' => 'banca',
            'entidad_id' => $banca->id,
            'moneda' => $moneda,
            'limite_maximo' => $limiteMaximo,
        ]);
    }
}
