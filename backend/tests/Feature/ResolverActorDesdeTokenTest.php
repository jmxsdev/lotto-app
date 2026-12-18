<?php

namespace Tests\Feature;

use App\Models\Banca;
use App\Models\Operador;
use App\Models\User;
use Database\Seeders\EntidadesRaizSeeder;
use Database\Seeders\OperadoresSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Database\Seeders\UsersSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\PersonalAccessToken;
use Lotto\Kernel\Identidad\Domain\Nivel;
use Lotto\Kernel\Jerarquia\Domain\Alcance;
use Lotto\KernelLaravel\Auth\ResolverActorDesdeToken;
use Lotto\KernelLaravel\Persistencia\ResolverActor;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Adaptador Sanctum: resuelve el `Actor` del kernel desde un
 * `PersonalAccessToken` real, delegando en `ResolverActor`.
 *
 * Fail-closed: si el token no pertenece a un usuario, o si el usuario no se
 * puede traducir a un actor, el llamador no recibe actor.
 */
final class ResolverActorDesdeTokenTest extends TestCase
{
    use RefreshDatabase;

    private ResolverActorDesdeToken $adaptador;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([
            RolesAndPermissionsSeeder::class,
            UsersSeeder::class,
            EntidadesRaizSeeder::class,
            OperadoresSeeder::class,
        ]);

        $this->adaptador = new ResolverActorDesdeToken(new ResolverActor);
    }

    public function test_resuelve_la_raiz_del_operador_activo_desde_un_token_real(): void
    {
        $user = User::query()->where('email', 'master@lotto.com')->firstOrFail();
        $entidad = $user->operador?->entidad;

        $actor = $this->adaptador->desde($user->createToken('taquilla-token')->accessToken);

        $this->assertTrue($actor->esNegocio());
        $this->assertSame(Nivel::Master, $actor->nivel);
        $this->assertCount(1, $actor->raices());
        $this->assertSame(Nivel::Master, $actor->raices()[0]->nivel);
        $this->assertSame($entidad->id, $actor->raices()[0]->id);
    }

    public function test_usuario_sin_operador_queda_sin_raices(): void
    {
        $user = User::factory()->withRole('master')->create();

        $actor = $this->adaptador->desde($user->createToken('taquilla-token')->accessToken);

        $this->assertSame([], $actor->raices());
        $this->assertTrue(Alcance::para($actor)->esVacio());
    }

    public function test_operador_inactivo_no_aporta_raices(): void
    {
        $user = User::query()->where('email', 'master@lotto.com')->firstOrFail();
        $token = $user->createToken('taquilla-token')->accessToken;

        $user->operador?->update(['active' => false]);
        $user->unsetRelation('operador');

        $actor = $this->adaptador->desde($token);

        $this->assertSame([], $actor->raices());
    }

    public function test_system_admin_se_resuelve_como_actor_de_sistema(): void
    {
        Role::create(['name' => 'system_admin', 'guard_name' => 'api']);
        $user = User::factory()->create();
        $user->assignRole('system_admin');

        $actor = $this->adaptador->desde($user->createToken('taquilla-token')->accessToken);

        $this->assertTrue($actor->esSistema());
        $this->assertNull($actor->rol);
        $this->assertNull($actor->nivel);
        $this->assertSame([], $actor->raices());
    }

    public function test_usuario_sin_rol_de_negocio_propaga_la_excepcion(): void
    {
        $user = User::factory()->create();

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('El usuario no tiene un rol de negocio.');

        $this->adaptador->desde($user->createToken('taquilla-token')->accessToken);
    }

    public function test_rol_fuera_del_catalogo_propaga_la_excepcion(): void
    {
        Role::create(['name' => 'auditor', 'guard_name' => 'api']);
        $user = User::factory()->create();
        $user->assignRole('auditor');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("El rol 'auditor' no pertenece al catálogo de negocio.");

        $this->adaptador->desde($user->createToken('taquilla-token')->accessToken);
    }

    public function test_operador_de_nivel_distinto_al_rol_propaga_la_excepcion(): void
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

        $this->adaptador->desde($user->createToken('taquilla-token')->accessToken);
    }

    public function test_token_sin_tokenable_lanza_excepcion(): void
    {
        $token = $this->tokenDe('App\Models\User', 999999);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('El token no pertenece a un usuario.');

        $this->adaptador->desde($token);
    }

    public function test_token_de_un_tokenable_que_no_es_usuario_lanza_excepcion(): void
    {
        $banca = Banca::factory()->create();
        $token = $this->tokenDe(Banca::class, $banca->id);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('El token no pertenece a un usuario.');

        $this->adaptador->desde($token);
    }

    /**
     * Token persistido a mano: el `tokenable` no es un usuario de la app.
     */
    private function tokenDe(string $tokenableType, int $tokenableId): PersonalAccessToken
    {
        $token = new PersonalAccessToken([
            'name' => 'tercero',
            'token' => hash('sha256', 'tercero'),
            'abilities' => ['*'],
        ]);

        $token->tokenable_type = $tokenableType;
        $token->tokenable_id = $tokenableId;
        $token->save();

        return $token;
    }
}
