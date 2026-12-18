<?php

namespace Tests\Feature;

use App\Models\Agencia;
use App\Models\Banca;
use App\Models\Grupo;
use App\Models\Operador;
use App\Models\Taquilla;
use App\Models\User;
use App\Policies\UserPolicy;
use App\Support\Scope\AlcanceService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Alcance de los actores sin operador activo.
 *
 * El ámbito de un usuario sale de su operador: sin operador no hay nodo, el
 * actor no tiene subárbol y la policy deniega. No hay vía alternativa por
 * columnas del usuario.
 */
final class AlcanceUsuariosSinOperadorTest extends TestCase
{
    use RefreshDatabase;

    private UserPolicy $policy;

    private AlcanceService $alcance;

    private Banca $banca;

    private Grupo $grupo;

    private Agencia $agencia;

    private Taquilla $taquilla;

    private Banca $otraBanca;

    private Grupo $otroGrupo;

    private Agencia $otraAgencia;

    private Taquilla $otraTaquilla;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);

        $this->policy = app(UserPolicy::class);
        $this->alcance = app(AlcanceService::class);

        $this->banca = Banca::factory()->create();
        $this->grupo = Grupo::factory()->create(['banca_id' => $this->banca->id]);
        $this->agencia = Agencia::factory()->create(['grupo_id' => $this->grupo->id]);
        $this->taquilla = Taquilla::factory()->create([
            'grupo_id' => $this->grupo->id,
            'agencia_id' => $this->agencia->id,
        ]);

        $this->otraBanca = Banca::factory()->create();
        $this->otroGrupo = Grupo::factory()->create(['banca_id' => $this->otraBanca->id]);
        $this->otraAgencia = Agencia::factory()->create(['grupo_id' => $this->otroGrupo->id]);
        $this->otraTaquilla = Taquilla::factory()->create([
            'grupo_id' => $this->otroGrupo->id,
            'agencia_id' => $this->otraAgencia->id,
        ]);
    }

    public function test_banca_sin_operador_no_gestiona_usuarios(): void
    {
        $actor = $this->usuarioSinOperador('banca');
        $propio = $this->usuarioSinOperador('grupo');
        $ajeno = $this->usuarioSinOperador('grupo');

        $this->assertNull($this->alcance->usuarioEnSubarbol($actor, $propio));
        $this->assertFalse($this->policy->update($actor, $propio));
        $this->assertFalse($this->policy->update($actor, $ajeno));
    }

    public function test_grupo_sin_operador_no_gestiona_usuarios(): void
    {
        $actor = $this->usuarioSinOperador('grupo');
        $propia = $this->usuarioSinOperador('agencia');
        $ajena = $this->usuarioSinOperador('agencia');

        $this->assertNull($this->alcance->usuarioEnSubarbol($actor, $propia));
        $this->assertFalse($this->policy->update($actor, $propia));
        $this->assertFalse($this->policy->update($actor, $ajena));
    }

    public function test_agencia_sin_operador_no_gestiona_usuarios(): void
    {
        $actor = $this->usuarioSinOperador('agencia');
        $propia = $this->usuarioSinOperador('taquilla');
        $ajena = $this->usuarioSinOperador('taquilla');

        $this->assertNull($this->alcance->usuarioEnSubarbol($actor, $propia));
        $this->assertFalse($this->policy->update($actor, $propia));
        $this->assertFalse($this->policy->update($actor, $ajena));
    }

    public function test_usuario_con_operador_gestiona_su_subarbol_y_no_el_ajeno(): void
    {
        $actor = $this->usuarioConOperador('banca', 'banca', $this->banca->id);
        $propio = $this->usuarioConOperador('grupo', 'grupo', $this->grupo->id);
        $ajeno = $this->usuarioConOperador('grupo', 'grupo', $this->otroGrupo->id);

        $this->assertTrue($this->alcance->usuarioEnSubarbol($actor, $propio));
        $this->assertFalse($this->alcance->usuarioEnSubarbol($actor, $ajeno));
        $this->assertTrue($this->policy->update($actor, $propio));
        $this->assertFalse($this->policy->update($actor, $ajeno));
    }

    private function usuarioSinOperador(string $rol): User
    {
        return User::factory()->withRole($rol)->create();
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
