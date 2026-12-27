<?php

namespace Tests\Unit;

use App\Models\Agencia;
use App\Models\Banca;
use App\Models\Grupo;
use App\Models\Master;
use App\Models\Operador;
use App\Models\SuperMaster;
use App\Models\Taquilla;
use App\Models\User;
use App\Support\Scope\AmbitoDeUsuario;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * El ámbito de negocio de un usuario sale de su operador activo: la entidad
 * que opera y la cadena de ancestros de esa entidad. Sin operador no hay
 * ámbito, y los identificadores que la API expone son estos mismos.
 */
final class AmbitoDeUsuarioTest extends TestCase
{
    use RefreshDatabase;

    public function test_sin_operador_no_hay_ambito(): void
    {
        $user = User::factory()->create();

        $ambito = AmbitoDeUsuario::desdeOperador($user);

        $this->assertNull($ambito->bancaId());
        $this->assertNull($ambito->grupoId());
        $this->assertNull($ambito->agenciaId());
        $this->assertNull($ambito->taquillaId());
    }

    public function test_usuario_nulo_no_tiene_ambito(): void
    {
        $ambito = AmbitoDeUsuario::desdeOperador(null);

        $this->assertNull($ambito->bancaId());
        $this->assertNull($ambito->grupoId());
        $this->assertNull($ambito->agenciaId());
        $this->assertNull($ambito->taquillaId());
    }

    public function test_operador_de_banca_resuelve_solo_la_banca(): void
    {
        $banca = Banca::factory()->create();
        $user = $this->usuarioConOperador($banca, 'banca');

        $ambito = AmbitoDeUsuario::desdeOperador($user);

        $this->assertSame($banca->id, $ambito->bancaId());
        $this->assertNull($ambito->grupoId());
        $this->assertNull($ambito->agenciaId());
        $this->assertNull($ambito->taquillaId());
    }

    public function test_operador_de_grupo_resuelve_banca_y_grupo(): void
    {
        $banca = Banca::factory()->create();
        $grupo = Grupo::factory()->create(['banca_id' => $banca->id]);
        $user = $this->usuarioConOperador($grupo, 'grupo');

        $ambito = AmbitoDeUsuario::desdeOperador($user);

        $this->assertSame($banca->id, $ambito->bancaId());
        $this->assertSame($grupo->id, $ambito->grupoId());
        $this->assertNull($ambito->agenciaId());
        $this->assertNull($ambito->taquillaId());
    }

    public function test_operador_de_agencia_resuelve_banca_grupo_y_agencia(): void
    {
        $banca = Banca::factory()->create();
        $grupo = Grupo::factory()->create(['banca_id' => $banca->id]);
        $agencia = Agencia::factory()->create(['grupo_id' => $grupo->id]);
        $user = $this->usuarioConOperador($agencia, 'agencia');

        $ambito = AmbitoDeUsuario::desdeOperador($user);

        $this->assertSame($banca->id, $ambito->bancaId());
        $this->assertSame($grupo->id, $ambito->grupoId());
        $this->assertSame($agencia->id, $ambito->agenciaId());
        $this->assertNull($ambito->taquillaId());
    }

    public function test_operador_de_taquilla_resuelve_la_cadena_completa(): void
    {
        $banca = Banca::factory()->create();
        $grupo = Grupo::factory()->create(['banca_id' => $banca->id]);
        $agencia = Agencia::factory()->create(['grupo_id' => $grupo->id]);
        $taquilla = Taquilla::factory()->create([
            'grupo_id' => $grupo->id,
            'agencia_id' => $agencia->id,
        ]);
        $user = $this->usuarioConOperador($taquilla, 'taquilla');

        $ambito = AmbitoDeUsuario::desdeOperador($user);

        $this->assertSame($banca->id, $ambito->bancaId());
        $this->assertSame($grupo->id, $ambito->grupoId());
        $this->assertSame($agencia->id, $ambito->agenciaId());
        $this->assertSame($taquilla->id, $ambito->taquillaId());
    }

    public function test_operador_de_taquilla_sin_local_explicito_resuelve_su_local(): void
    {
        // Sin agencia explícita, la factory asigna el local del grupo: el
        // ámbito siempre llega hasta la agencia.
        $banca = Banca::factory()->create();
        $grupo = Grupo::factory()->create(['banca_id' => $banca->id]);
        $taquilla = Taquilla::factory()->create(['grupo_id' => $grupo->id]);
        $user = $this->usuarioConOperador($taquilla, 'taquilla');

        $ambito = AmbitoDeUsuario::desdeOperador($user);

        $this->assertSame($banca->id, $ambito->bancaId());
        $this->assertSame($grupo->id, $ambito->grupoId());
        $this->assertSame($taquilla->agencia_id, $ambito->agenciaId());
        $this->assertSame($taquilla->id, $ambito->taquillaId());
    }

    public function test_operador_de_master_no_resuelve_niveles_de_negocio(): void
    {
        $super = SuperMaster::factory()->create();
        $master = Master::factory()->create(['super_master_id' => $super->id]);
        $user = $this->usuarioConOperador($master, 'master');

        $ambito = AmbitoDeUsuario::desdeOperador($user);

        $this->assertNull($ambito->bancaId());
        $this->assertNull($ambito->grupoId());
        $this->assertNull($ambito->agenciaId());
        $this->assertNull($ambito->taquillaId());
    }

    public function test_operador_inactivo_no_resuelve_ambito(): void
    {
        $banca = Banca::factory()->create();
        $user = User::factory()->create();

        Operador::query()->create([
            'user_id' => $user->id,
            'entidad_tipo' => 'banca',
            'entidad_id' => $banca->id,
            'active' => false,
        ]);

        $ambito = AmbitoDeUsuario::desdeOperador($user->fresh());

        $this->assertNull($ambito->bancaId());
        $this->assertNull($ambito->grupoId());
        $this->assertNull($ambito->agenciaId());
        $this->assertNull($ambito->taquillaId());
    }

    public function test_el_ambito_expuesto_por_el_usuario_sale_de_su_operador(): void
    {
        $banca = Banca::factory()->create();
        $grupo = Grupo::factory()->create(['banca_id' => $banca->id]);
        $user = $this->usuarioConOperador($grupo, 'grupo');

        $this->assertSame($banca->id, $user->banca_id);
        $this->assertSame($grupo->id, $user->grupo_id);
        $this->assertNull($user->agencia_id);
        $this->assertNull($user->taquilla_id);
    }

    public function test_un_fixture_con_vinculo_declarado_opera_esa_entidad(): void
    {
        $banca = Banca::factory()->create();
        $grupo = Grupo::factory()->create(['banca_id' => $banca->id]);

        $user = User::factory()->create([
            'banca_id' => $banca->id,
            'grupo_id' => $grupo->id,
        ]);

        $ambito = AmbitoDeUsuario::desdeOperador($user->fresh());

        $this->assertSame($banca->id, $ambito->bancaId());
        $this->assertSame($grupo->id, $ambito->grupoId());
        $this->assertNull($ambito->agenciaId());
        $this->assertNull($ambito->taquillaId());
    }

    /**
     * @param  array<string, mixed>  $atributos
     */
    private function usuarioConOperador(Model $entidad, string $tipo, array $atributos = []): User
    {
        $user = User::factory()->create($atributos);

        Operador::query()->create([
            'user_id' => $user->id,
            'entidad_tipo' => $tipo,
            'entidad_id' => $entidad->id,
            'active' => true,
        ]);

        return $user->fresh();
    }
}
