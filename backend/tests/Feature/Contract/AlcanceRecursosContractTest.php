<?php

namespace Tests\Feature\Contract;

use App\Models\Agencia;
use App\Models\Apuesta;
use App\Models\AuditEvent;
use App\Models\Banca;
use App\Models\CierreCaja;
use App\Models\Grupo;
use App\Models\Juego;
use App\Models\JuegoLimite;
use App\Models\Master;
use App\Models\Operador;
use App\Models\Taquilla;
use App\Models\Ticket;
use App\Models\User;
use App\Support\Scope\AlcanceService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * 3.6 — visibilidad y operación de recursos de negocio sobre la política pura.
 *
 * Actores con operador activo (árbol sembrado) y un árbol ajeno con su propio
 * master/super_master. Cubre apuestas, tickets, cierres, límites y comisiones.
 */
final class AlcanceRecursosContractTest extends TestCase
{
    use RefreshDatabase;

    private AlcanceService $alcance;

    private User $super;

    private User $master;

    private User $banca;

    private User $grupo;

    private User $agencia;

    private User $agenciaHermana;

    private User $taquilla;

    private User $sinRol;

    /** @var array<string, mixed> */
    private array $propio = [];

    /** @var array<string, mixed> */
    private array $ajeno = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);

        $this->alcance = app(AlcanceService::class);

        $this->super = $this->user('super@lotto.com', 'super_master');
        $this->master = $this->user('master@lotto.com', 'master');
        $this->banca = $this->user('banca@lotto.com', 'banca');
        $this->grupo = $this->user('grupo@lotto.com', 'grupo');
        $this->agencia = $this->user('agencia@lotto.com', 'agencia');
        $this->taquilla = $this->user('taquilla@lotto.com', 'taquilla');
        $this->sinRol = User::factory()->create();

        $taquilla = Taquilla::where('code', 'TT001')->firstOrFail();
        $agencia = Agencia::where('code', 'LT001')->firstOrFail();
        $grupo = Grupo::where('code', 'GT001')->firstOrFail();
        $taquilla->update([
            'grupo_id' => $grupo->id,
            'agencia_id' => $agencia->id,
        ]);

        $this->propio = $this->crearRecursos(
            $taquilla,
            (int) $taquilla->grupo->banca_id,
            (int) $grupo->id,
        );

        // Segundo local del mismo grupo: valida agencia→grupo al operar.
        $hermana = Agencia::factory()->create(['grupo_id' => $grupo->id]);
        $this->agenciaHermana = User::factory()->withRole('agencia')->create([
            'banca_id' => $taquilla->grupo->banca_id,
            'grupo_id' => $grupo->id,
            'agencia_id' => $hermana->id,
        ]);
        Operador::create([
            'user_id' => $this->agenciaHermana->id,
            'entidad_tipo' => 'agencia',
            'entidad_id' => $hermana->id,
            'active' => true,
        ]);

        $this->ajeno = $this->crearArbolAjeno();
    }

    public function test_apuesta_visible_en_su_arbol_y_denegada_fuera(): void
    {
        foreach ($this->actores() as $actor) {
            $this->assertTrue(
                $this->alcance->alcanceDeEntidad($actor, 'apuesta', $this->propio['apuesta']),
            );
            $this->assertFalse(
                $this->alcance->alcanceDeEntidad($actor, 'apuesta', $this->ajeno['apuesta']),
            );
        }
    }

    public function test_cierre_visible_en_su_arbol_y_denegado_fuera(): void
    {
        foreach ($this->actores() as $actor) {
            $this->assertTrue(
                $this->alcance->alcanceDeEntidad($actor, 'cierre', $this->propio['cierre']),
            );
            $this->assertFalse(
                $this->alcance->alcanceDeEntidad($actor, 'cierre', $this->ajeno['cierre']),
            );
        }
    }

    public function test_ticket_sigue_el_arbol_para_agencia_y_super(): void
    {
        foreach ([$this->master, $this->banca, $this->grupo, $this->taquilla, $this->agencia, $this->super] as $actor) {
            $this->assertTrue(
                $this->alcance->alcanceDeEntidad($actor, 'ticket', $this->propio['ticket']),
            );
            $this->assertFalse(
                $this->alcance->alcanceDeEntidad($actor, 'ticket', $this->ajeno['ticket']),
            );
        }

        // Sin rol no hay árbol: fail-closed (D-03).
        $this->assertFalse(
            $this->alcance->alcanceDeEntidad($this->sinRol, 'ticket', $this->propio['ticket']),
        );
        $this->assertFalse(
            $this->alcance->alcanceDeEntidad($this->sinRol, 'ticket', $this->ajeno['ticket']),
        );
    }

    public function test_operar_taquilla_propia_y_ajena(): void
    {
        $propia = $this->propio['taquilla'];
        $ajena = $this->ajeno['taquilla'];

        foreach ($this->actores() as $actor) {
            $this->assertTrue($this->alcance->puedeOperarTaquilla($actor, $propia));
            $this->assertFalse($this->alcance->puedeOperarTaquilla($actor, $ajena));
        }

        // Variante agencia→grupo: el local hermano opera la taquilla del grupo.
        $this->assertTrue($this->alcance->puedeOperarTaquilla($this->agenciaHermana, $propia));
        $this->assertFalse($this->alcance->puedeOperarTaquilla($this->agenciaHermana, $ajena));
        $this->assertFalse($this->alcance->puedeOperarTaquilla($this->sinRol, $propia));
    }

    public function test_limite_de_banca_se_hereda_a_agencia_pero_no_a_grupo(): void
    {
        $banca = $this->propio['limiteBanca'];
        $grupo = $this->propio['limiteGrupo'];

        $this->assertTrue($this->alcance->alcanceDeEntidad($this->super, 'limite', $banca));
        $this->assertTrue($this->alcance->alcanceDeEntidad($this->master, 'limite', $banca));
        $this->assertTrue($this->alcance->alcanceDeEntidad($this->banca, 'limite', $banca));
        $this->assertTrue($this->alcance->alcanceDeEntidad($this->agencia, 'limite', $banca));
        $this->assertFalse($this->alcance->alcanceDeEntidad($this->grupo, 'limite', $banca));
        $this->assertFalse($this->alcance->alcanceDeEntidad($this->taquilla, 'limite', $banca));

        $this->assertTrue($this->alcance->alcanceDeEntidad($this->super, 'limite', $grupo));
        $this->assertTrue($this->alcance->alcanceDeEntidad($this->master, 'limite', $grupo));
        $this->assertTrue($this->alcance->alcanceDeEntidad($this->banca, 'limite', $grupo));
        $this->assertTrue($this->alcance->alcanceDeEntidad($this->grupo, 'limite', $grupo));
        $this->assertTrue($this->alcance->alcanceDeEntidad($this->agencia, 'limite', $grupo));
        $this->assertFalse($this->alcance->alcanceDeEntidad($this->taquilla, 'limite', $grupo));

        foreach ($this->actores() as $actor) {
            $this->assertFalse(
                $this->alcance->alcanceDeEntidad($actor, 'limite', $this->ajeno['limiteBanca']),
            );
        }
    }

    public function test_comisiones_master_y_super_usan_su_arbol(): void
    {
        $bancas = $this->alcance->bancasParaComisiones($this->master);

        $this->assertContains((int) $this->propio['taquilla']->grupo->banca_id, $bancas);
        $this->assertNotContains((int) $this->ajeno['banca']->id, $bancas);

        $bancasSuper = $this->alcance->bancasParaComisiones($this->super);

        $this->assertNotNull($bancasSuper);
        $this->assertContains((int) $this->propio['taquilla']->grupo->banca_id, $bancasSuper);
        $this->assertNotContains((int) $this->ajeno['banca']->id, $bancasSuper);

        $foreignMaster = $this->ajeno['master'];
        $foreignUser = User::factory()->withRole('master')->create();
        Operador::create([
            'user_id' => $foreignUser->id,
            'entidad_tipo' => 'master',
            'entidad_id' => $foreignMaster->id,
            'active' => true,
        ]);

        $this->assertSame(
            [(int) $this->ajeno['banca']->id],
            $this->alcance->bancasParaComisiones($foreignUser),
        );
    }

    public function test_auditoria_master_aisla_su_arbol(): void
    {
        $propiaBanca = (int) $this->propio['taquilla']->grupo->banca_id;
        $ajenaBanca = (int) $this->ajeno['banca']->id;

        $propio = $this->auditEvent($propiaBanca);
        $ajeno = $this->auditEvent($ajenaBanca);
        $global = $this->auditEvent(null);

        $ids = $this->alcance
            ->applyToAuditoria(AuditEvent::query(), $this->master)
            ->pluck('id')
            ->all();

        $this->assertContains($propio->id, $ids);
        $this->assertNotContains($ajeno->id, $ids);
        $this->assertNotContains($global->id, $ids);
    }

    private function auditEvent(?int $bancaId): AuditEvent
    {
        return AuditEvent::create([
            'event_uuid' => (string) Str::uuid(),
            'occurred_at' => now(),
            'actor_type' => 'user',
            'action' => 'test.event',
            'banca_id' => $bancaId,
        ]);
    }

    /**
     * @return array<int, User>
     */
    private function actores(): array
    {
        return [
            $this->super,
            $this->master,
            $this->banca,
            $this->grupo,
            $this->agencia,
            $this->taquilla,
        ];
    }

    private function user(string $email, string $rol): User
    {
        $user = User::where('email', $email)->firstOrFail();
        $user->assignRole($rol);

        return $user;
    }

    /**
     * @return array<string, mixed>
     */
    private function crearRecursos(Taquilla $taquilla, int $bancaId, int $grupoId): array
    {
        $juego = Juego::create([
            'name' => 'Juego Alcance '.uniqid(),
            'slug' => 'alcance-'.uniqid(),
            'type' => 'bingo',
            'active' => true,
        ]);
        $super = User::where('email', 'super@lotto.com')->firstOrFail();

        return [
            'taquilla' => $taquilla,
            'apuesta' => Apuesta::create([
                'taquilla_id' => $taquilla->id,
                'juego_id' => $juego->id,
                'combinacion' => ['animal' => 'Perro', 'numero' => 5],
                'amount_bs' => 100,
                'amount_usd' => 0,
                'exchange_rate_applied' => 36.50,
                'total_bs_equivalent' => 100,
                'estado' => 'pendiente',
                'fecha_hora' => now(),
                'sorteo_hora' => now()->addHour(),
            ]),
            'ticket' => Ticket::create([
                'ticket_code' => 'T-'.uniqid(),
                'taquilla_id' => $taquilla->id,
                'estado' => 'pendiente',
            ]),
            'cierre' => CierreCaja::create([
                'taquilla_id' => $taquilla->id,
                'fecha_inicio' => now()->subDay(),
                'exchange_rate_cierre' => 36.50,
                'created_by' => $super->id,
            ]),
            'limiteBanca' => JuegoLimite::create([
                'juego_id' => $juego->id,
                'banca_id' => $bancaId,
                'moneda' => 'bs',
                'limite_minimo' => 1,
            ]),
            'limiteGrupo' => JuegoLimite::create([
                'juego_id' => $juego->id,
                'banca_id' => $bancaId,
                'grupo_id' => $grupoId,
                'moneda' => 'usd',
                'limite_minimo' => 1,
            ]),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function crearArbolAjeno(): array
    {
        $master = Master::factory()->create();
        $banca = Banca::factory()->create(['master_id' => $master->id]);
        $grupo = Grupo::factory()->create(['banca_id' => $banca->id]);
        $agencia = Agencia::factory()->create(['grupo_id' => $grupo->id]);
        $taquilla = Taquilla::factory()->create([
            'grupo_id' => $grupo->id,
            'agencia_id' => $agencia->id,
        ]);

        return $this->crearRecursos($taquilla, (int) $banca->id, (int) $grupo->id) + [
            'master' => $master,
            'banca' => $banca,
            'grupo' => $grupo,
            'agencia' => $agencia,
        ];
    }
}
