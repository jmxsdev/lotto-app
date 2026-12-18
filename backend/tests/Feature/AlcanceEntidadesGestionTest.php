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

    public function test_banca_gestiona_su_propia_banca(): void
    {
        $banca = Banca::factory()->create();
        $user = User::factory()->withRole('banca')->create([
            'banca_id' => $banca->id,
        ]);

        $this->assertTrue($this->alcance->puedeGestionar(
            $user,
            'banca',
            $banca,
        ));
    }

    public function test_super_master_no_gestiona_entidades_de_otro_arbol(): void
    {
        $otraBanca = Banca::factory()->create();
        $otroGrupo = Grupo::factory()->create(['banca_id' => $otraBanca->id]);
        $otraAgencia = Agencia::factory()->create(['grupo_id' => $otroGrupo->id]);
        $super = $this->user('super@lotto.com');

        $this->assertFalse($this->alcance->puedeGestionar($super, 'banca', $otraBanca));
        $this->assertFalse($this->alcance->puedeGestionar($super, 'grupo', $otroGrupo));
        $this->assertFalse($this->alcance->puedeGestionar($super, 'agencia', $otraAgencia));
    }

    public function test_super_master_no_gestiona_la_entidad_super_master_de_otro_arbol(): void
    {
        $super = $this->user('super@lotto.com');
        $superAjeno = $this->superEntityFor($this->superAjenoUser());

        $this->assertFalse($this->alcance->puedeGestionar($super, 'super_master', $superAjeno));

        // Control positivo: la raíz de su propio árbol sigue gestionándose.
        $this->assertTrue($this->alcance->puedeGestionar(
            $super,
            'super_master',
            $super->operador->entidad,
        ));
    }

    public function test_super_master_sin_operador_activo_no_gestiona_ninguna_entidad_super_master(): void
    {
        $sinArbol = User::factory()->withRole('super_master')->create([
            'email' => 'super-sin-arbol@lotto.com',
        ]);

        $this->assertFalse($this->alcance->puedeGestionar(
            $sinArbol,
            'super_master',
            $this->superEntityFor($this->superAjenoUser()),
        ));

        $this->assertFalse($this->alcance->puedeGestionar(
            $sinArbol,
            'super_master',
            $this->user('super@lotto.com')->operador->entidad,
        ));
    }

    public function test_master_gestiona_grupo_y_agencia_de_su_arbol(): void
    {
        $master = $this->user('master@lotto.com');

        $this->assertTrue($this->alcance->puedeGestionar($master, 'grupo', $this->grupo()));
        $this->assertTrue($this->alcance->puedeGestionar($master, 'agencia', $this->agencia()));
    }

    private function user(string $email): User
    {
        return User::where('email', $email)->firstOrFail();
    }

    /**
     * Usuario super_master de un árbol distinto al sembrado, con su entidad
     * raíz y su operador activo.
     */
    private function superAjenoUser(): User
    {
        return User::factory()->withRole('super_master')->create([
            'email' => 'super-ajeno@lotto.com',
        ]);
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
