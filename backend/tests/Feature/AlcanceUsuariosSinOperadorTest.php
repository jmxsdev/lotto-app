<?php

namespace Tests\Feature;

use App\Models\Agencia;
use App\Models\Banca;
use App\Models\Grupo;
use App\Models\Taquilla;
use App\Models\User;
use App\Policies\UserPolicy;
use App\Support\Scope\AlcanceService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Regresión de actores sin operador (usuarios creados por API).
 *
 * `ResolverActor` devuelve un Actor sin raíces cuando el usuario no tiene
 * operador activo. La fachada debe devolver null para que `UserPolicy` use el
 * fallback legacy por `users.*_id`, no false (denegación definitiva).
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

    public function test_banca_sin_operador_gestiona_su_subarbol_y_no_el_ajeno(): void
    {
        $actor = $this->bancaUser($this->banca);
        $propio = $this->grupoUser($this->banca, $this->grupo);
        $ajeno = $this->grupoUser($this->otraBanca, $this->otroGrupo);

        $this->assertNull($this->alcance->usuarioEnSubarbol($actor, $propio));
        $this->assertTrue($this->policy->update($actor, $propio));
        $this->assertFalse($this->policy->update($actor, $ajeno));
    }

    public function test_grupo_sin_operador_gestiona_su_agencia_y_no_la_ajena(): void
    {
        $actor = $this->grupoUser($this->banca, $this->grupo);
        $propia = $this->agenciaUser($this->banca, $this->grupo, $this->agencia);
        $ajena = $this->agenciaUser($this->otraBanca, $this->otroGrupo, $this->otraAgencia);

        $this->assertNull($this->alcance->usuarioEnSubarbol($actor, $propia));
        $this->assertTrue($this->policy->update($actor, $propia));
        $this->assertFalse($this->policy->update($actor, $ajena));
    }

    public function test_agencia_sin_operador_gestiona_su_taquilla_y_no_la_ajena(): void
    {
        $actor = $this->agenciaUser($this->banca, $this->grupo, $this->agencia);
        $propia = $this->taquillaUser($this->banca, $this->grupo, $this->agencia, $this->taquilla);
        $ajena = $this->taquillaUser($this->otraBanca, $this->otroGrupo, $this->otraAgencia, $this->otraTaquilla);

        $this->assertNull($this->alcance->usuarioEnSubarbol($actor, $propia));
        $this->assertTrue($this->policy->update($actor, $propia));
        $this->assertFalse($this->policy->update($actor, $ajena));
    }

    private function bancaUser(Banca $banca): User
    {
        return User::factory()->withRole('banca')->create([
            'banca_id' => $banca->id,
        ]);
    }

    private function grupoUser(Banca $banca, Grupo $grupo): User
    {
        return User::factory()->withRole('grupo')->create([
            'banca_id' => $banca->id,
            'grupo_id' => $grupo->id,
        ]);
    }

    private function agenciaUser(Banca $banca, Grupo $grupo, Agencia $agencia): User
    {
        return User::factory()->withRole('agencia')->create([
            'banca_id' => $banca->id,
            'grupo_id' => $grupo->id,
            'agencia_id' => $agencia->id,
        ]);
    }

    private function taquillaUser(
        Banca $banca,
        Grupo $grupo,
        Agencia $agencia,
        Taquilla $taquilla,
    ): User {
        return User::factory()->withRole('taquilla')->create([
            'banca_id' => $banca->id,
            'grupo_id' => $grupo->id,
            'agencia_id' => $agencia->id,
            'taquilla_id' => $taquilla->id,
        ]);
    }
}
