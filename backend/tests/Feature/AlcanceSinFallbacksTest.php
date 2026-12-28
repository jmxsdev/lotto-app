<?php

namespace Tests\Feature;

use App\Models\Agencia;
use App\Models\Banca;
use App\Models\Grupo;
use App\Models\Juego;
use App\Models\JuegoLimite;
use App\Models\Operador;
use App\Models\Taquilla;
use App\Models\User;
use App\Support\Scope\AlcanceService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Sin fallbacks legacy: la agencia es un nodo más de la jerarquía.
 *
 * - Opera y ve solo su subárbol (su agencia y sus taquillas), nunca el del
 *   grupo al que pertenece ni locales hermanos del mismo grupo.
 * - Un actor sin operador activo no tiene raíces: los listados responden
 *   vacío y las decisiones sobre recursos deniegan.
 */
final class AlcanceSinFallbacksTest extends TestCase
{
    use RefreshDatabase;

    private AlcanceService $alcance;

    private Banca $banca;

    private Grupo $grupo;

    private Agencia $agenciaA;

    private Agencia $agenciaB;

    private Taquilla $taquillaA;

    private Taquilla $taquillaB;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);

        $this->alcance = app(AlcanceService::class);

        $this->banca = Banca::factory()->create();
        $this->grupo = Grupo::factory()->create(['banca_id' => $this->banca->id]);
        $this->agenciaA = Agencia::factory()->create(['grupo_id' => $this->grupo->id]);
        $this->agenciaB = Agencia::factory()->create(['grupo_id' => $this->grupo->id]);
        $this->taquillaA = Taquilla::factory()->create([
            'grupo_id' => $this->grupo->id,
            'agencia_id' => $this->agenciaA->id,
        ]);
        $this->taquillaB = Taquilla::factory()->create([
            'grupo_id' => $this->grupo->id,
            'agencia_id' => $this->agenciaB->id,
        ]);
    }

    public function test_agencia_solo_opera_las_taquillas_de_su_local(): void
    {
        $actor = $this->usuarioConOperador('agencia', 'agencia', $this->agenciaA->id);

        $this->assertTrue($this->alcance->puedeOperarTaquilla($actor, $this->taquillaA));
        $this->assertFalse($this->alcance->puedeOperarTaquilla($actor, $this->taquillaB));
    }

    public function test_grupo_si_opera_las_taquillas_de_todos_sus_locales(): void
    {
        $actor = $this->usuarioConOperador('grupo', 'grupo', $this->grupo->id);

        $this->assertTrue($this->alcance->puedeOperarTaquilla($actor, $this->taquillaA));
        $this->assertTrue($this->alcance->puedeOperarTaquilla($actor, $this->taquillaB));
    }

    public function test_agencia_no_ve_los_limites_de_sus_ancestros(): void
    {
        $actor = $this->usuarioConOperador('agencia', 'agencia', $this->agenciaA->id);
        $juego = $this->juego();

        $limiteGrupo = $this->limite($juego, 'grupo', $this->grupo->id);
        $limiteBanca = $this->limite($juego, 'banca', $this->banca->id);
        $limitePropio = $this->limite($juego, 'agencia', $this->agenciaA->id);
        $limiteTaquilla = $this->limite($juego, 'taquilla', $this->taquillaA->id);

        $this->assertFalse($this->alcance->alcanceDeEntidad($actor, 'limite', $limiteGrupo));
        $this->assertFalse($this->alcance->alcanceDeEntidad($actor, 'limite', $limiteBanca));
        $this->assertTrue($this->alcance->alcanceDeEntidad($actor, 'limite', $limitePropio));
        $this->assertTrue($this->alcance->alcanceDeEntidad($actor, 'limite', $limiteTaquilla));
    }

    public function test_actor_sin_operador_lista_usuarios_vacio(): void
    {
        $actor = User::factory()->withRole('taquilla')->create();

        $query = $this->alcance->applyToUsuarios(User::query(), $actor, 'Sin alcance.');

        $this->assertSame(0, $query->count());
    }

    private function juego(): Juego
    {
        return Juego::create([
            'name' => 'Juego alcance '.uniqid(),
            'slug' => 'juego-alcance-'.uniqid(),
            'type' => 'bingo',
            'active' => true,
        ]);
    }

    private function limite(Juego $juego, string $tipo, int $entidadId): JuegoLimite
    {
        return new JuegoLimite([
            'juego_id' => $juego->id,
            'entidad_tipo' => $tipo,
            'entidad_id' => $entidadId,
            'moneda' => 'bs',
            'limite_minimo' => 1,
        ]);
    }

    private function usuarioConOperador(string $rol, string $tipo, int $entidadId): User
    {
        $user = User::factory()->withRole($rol)->create();

        Operador::query()->create([
            'user_id' => $user->id,
            'entidad_tipo' => $tipo,
            'entidad_id' => $entidadId,
            'active' => true,
        ]);

        return $user->fresh();
    }
}
