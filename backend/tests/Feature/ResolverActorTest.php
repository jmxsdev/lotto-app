<?php

namespace Tests\Feature;

use App\Models\Agencia;
use App\Models\Banca;
use App\Models\Grupo;
use App\Models\Master;
use App\Models\Operador;
use App\Models\SuperMaster;
use App\Models\Taquilla;
use App\Models\User;
use Database\Seeders\EntidadesRaizSeeder;
use Database\Seeders\OperadoresSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Database\Seeders\UsersSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Lotto\Kernel\Identidad\Domain\Nivel;
use Lotto\Kernel\Jerarquia\Domain\Alcance;
use Lotto\KernelLaravel\Persistencia\ResolverActor;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class ResolverActorTest extends TestCase
{
    use RefreshDatabase;

    private ResolverActor $resolver;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([
            RolesAndPermissionsSeeder::class,
            UsersSeeder::class,
            EntidadesRaizSeeder::class,
            OperadoresSeeder::class,
        ]);

        $this->resolver = new ResolverActor;
    }

    public function test_resuelve_la_raiz_efectiva_de_cada_nivel(): void
    {
        $casos = [
            ['super@lotto.com', Nivel::SuperMaster, SuperMaster::class],
            ['master@lotto.com', Nivel::Master, Master::class],
            ['banca@lotto.com', Nivel::Banca, Banca::class],
            ['grupo@lotto.com', Nivel::Grupo, Grupo::class],
            ['agencia@lotto.com', Nivel::Agencia, Agencia::class],
            ['taquilla@lotto.com', Nivel::Taquilla, Taquilla::class],
        ];

        foreach ($casos as [$email, $nivel, $claseEntidad]) {
            $user = User::where('email', $email)->firstOrFail();
            $actor = $this->resolver->para($user);
            $entidad = $user->operador?->entidad;

            $this->assertInstanceOf($claseEntidad, $entidad);
            $this->assertTrue($actor->esNegocio());
            $this->assertSame($nivel, $actor->nivel);
            $this->assertCount(1, $actor->raices());
            $this->assertSame($nivel, $actor->raices()[0]->nivel);
            $this->assertSame($entidad->id, $actor->raices()[0]->id);
        }
    }

    public function test_usuario_sin_operador_queda_sin_raices_y_alcance_vacio(): void
    {
        $user = User::factory()->withRole('master')->create();

        $actor = $this->resolver->para($user);

        $this->assertSame([], $actor->raices());
        $this->assertTrue(Alcance::para($actor)->esVacio());
    }

    public function test_operador_inactivo_no_aporta_raices(): void
    {
        $user = User::where('email', 'master@lotto.com')->firstOrFail();
        $user->operador?->update(['active' => false]);
        $user->unsetRelation('operador');

        $actor = $this->resolver->para($user);

        $this->assertSame([], $actor->raices());
    }

    public function test_operador_de_nivel_distinto_al_rol_lanza_excepcion(): void
    {
        $banca = Banca::factory()->create();
        $user = User::factory()->withRole('master')->create();

        Operador::create([
            'user_id' => $user->id,
            'entidad_tipo' => 'banca',
            'entidad_id' => $banca->id,
            'active' => true,
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("El operador del usuario {$user->id} es banca y su rol es master.");

        $this->resolver->para($user);
    }

    public function test_usuario_sin_rol_lanza_excepcion(): void
    {
        $user = User::factory()->create();

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('El usuario no tiene un rol de negocio.');

        $this->resolver->para($user);
    }

    public function test_rol_fuera_del_catalogo_lanza_excepcion(): void
    {
        Role::create(['name' => 'auditor', 'guard_name' => 'api']);
        $user = User::factory()->create();
        $user->assignRole('auditor');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("El rol 'auditor' no pertenece al catálogo de negocio.");

        $this->resolver->para($user);
    }

    public function test_system_admin_se_resuelve_como_actor_de_sistema(): void
    {
        Role::create(['name' => 'system_admin', 'guard_name' => 'api']);
        $user = User::factory()->create();
        $user->assignRole('system_admin');

        $actor = $this->resolver->para($user);

        $this->assertTrue($actor->esSistema());
        $this->assertNull($actor->rol);
        $this->assertNull($actor->nivel);
        $this->assertSame([], $actor->raices());
    }
}
