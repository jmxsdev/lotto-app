<?php

namespace Tests\Feature;

use App\Models\Agencia;
use App\Models\Banca;
use App\Models\Grupo;
use App\Models\Taquilla;
use App\Models\User;
use App\Support\Scope\AlcanceService;
use Database\Seeders\EntidadesRaizSeeder;
use Database\Seeders\OperadoresSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Database\Seeders\UsersSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class AlcanceEntidadesGestionTest extends TestCase
{
    use RefreshDatabase;

    private AlcanceService $alcance;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([
            RolesAndPermissionsSeeder::class,
            UsersSeeder::class,
            EntidadesRaizSeeder::class,
            OperadoresSeeder::class,
        ]);

        $this->alcance = app(AlcanceService::class);
    }

    public function test_banca_puede_gestionarse_a_si_misma(): void
    {
        $this->assertTrue($this->alcance->puedeGestionar(
            $this->user('banca@lotto.com'),
            'banca',
            $this->banca(),
        ));
    }

    public function test_banca_no_gestiona_otra_banca(): void
    {
        $otra = Banca::factory()->create(['master_id' => $this->banca()->master_id]);

        $this->assertFalse($this->alcance->puedeGestionar(
            $this->user('banca@lotto.com'),
            'banca',
            $otra,
        ));
    }

    public function test_master_gestiona_su_banca(): void
    {
        $this->assertTrue($this->alcance->puedeGestionar(
            $this->user('master@lotto.com'),
            'banca',
            $this->banca(),
        ));
    }

    public function test_grupo_no_gestiona_la_banca_padre(): void
    {
        $this->assertFalse($this->alcance->puedeGestionar(
            $this->user('grupo@lotto.com'),
            'banca',
            $this->banca(),
        ));
    }

    public function test_banca_gestiona_su_grupo_y_grupo_su_agencia(): void
    {
        $this->assertTrue($this->alcance->puedeGestionar(
            $this->user('banca@lotto.com'),
            'grupo',
            $this->grupo(),
        ));

        $this->assertTrue($this->alcance->puedeGestionar(
            $this->user('grupo@lotto.com'),
            'agencia',
            $this->agencia(),
        ));
    }

    public function test_agencia_no_gestiona_su_grupo_padre(): void
    {
        $this->assertFalse($this->alcance->puedeGestionar(
            $this->user('agencia@lotto.com'),
            'grupo',
            $this->grupo(),
        ));
    }

    public function test_agencia_y_grupo_se_gestionan_a_si_mismos(): void
    {
        $this->assertTrue($this->alcance->puedeGestionar(
            $this->user('agencia@lotto.com'),
            'agencia',
            $this->agencia(),
        ));

        $this->assertTrue($this->alcance->puedeGestionar(
            $this->user('grupo@lotto.com'),
            'grupo',
            $this->grupo(),
        ));
    }

    public function test_taquilla_sigue_sin_gestionarse_a_si_misma(): void
    {
        $this->assertFalse($this->alcance->puedeGestionar(
            $this->user('taquilla@lotto.com'),
            'taquilla',
            Taquilla::where('code', 'TT001')->firstOrFail(),
        ));
    }

    private function user(string $email): User
    {
        return User::where('email', $email)->firstOrFail();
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
}
