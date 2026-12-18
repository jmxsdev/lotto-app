<?php

namespace Tests\Feature\Contract;

use App\Models\Agencia;
use App\Models\Banca;
use App\Models\Grupo;
use App\Models\Master;
use App\Models\Operador;
use App\Models\Taquilla;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Contrato HTTP del usuario actual y del listado de usuarios.
 *
 * Las columnas de proyección de `users` ya no existen: los identificadores de
 * banca, grupo, agencia y taquilla que la API expone salen del operador activo
 * del usuario, y el filtro del listado se construye desde ese mismo operador.
 */
final class UsuarioActualContractTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
    }

    public function test_payload_expone_los_identificadores_derivados_del_operador(): void
    {
        [$banca, $grupo, $agencia, $taquilla] = $this->cadena();
        $user = $this->usuarioConOperador($taquilla, 'taquilla');

        $response = $this->actingAs($user, 'sanctum')->getJson('/api/v1/user');

        $response->assertOk()
            ->assertJsonPath('banca_id', $banca->id)
            ->assertJsonPath('grupo_id', $grupo->id)
            ->assertJsonPath('agencia_id', $agencia->id)
            ->assertJsonPath('taquilla_id', $taquilla->id)
            ->assertJsonPath('entidad.tipo', 'taquilla')
            ->assertJsonPath('entidad.id', $taquilla->id);
    }

    public function test_payload_de_un_operador_de_grupo_expone_solo_su_cadena(): void
    {
        [$banca, $grupo] = $this->cadena();
        $user = $this->usuarioConOperador($grupo, 'grupo');

        $response = $this->actingAs($user, 'sanctum')->getJson('/api/v1/user');

        $response->assertOk()
            ->assertJsonPath('banca_id', $banca->id)
            ->assertJsonPath('grupo_id', $grupo->id)
            ->assertJsonPath('agencia_id', null)
            ->assertJsonPath('taquilla_id', null)
            ->assertJsonPath('entidad.tipo', 'grupo');
    }

    public function test_usuario_sin_operador_expone_los_identificadores_en_null(): void
    {
        $user = User::factory()->withRole('banca')->create();

        $response = $this->actingAs($user, 'sanctum')->getJson('/api/v1/user');

        $response->assertOk()
            ->assertJsonPath('banca_id', null)
            ->assertJsonPath('grupo_id', null)
            ->assertJsonPath('agencia_id', null)
            ->assertJsonPath('taquilla_id', null)
            ->assertJsonPath('entidad', null);
    }

    public function test_listado_filtra_por_banca_resolviendo_desde_el_operador(): void
    {
        $super = User::factory()->withRole('super_master')->create();
        $superEntity = $this->superEntityFor($super);
        $master = Master::factory()->create(['super_master_id' => $superEntity->id]);

        $bancaPropia = Banca::factory()->create(['master_id' => $master->id]);
        $grupoPropio = Grupo::factory()->create(['banca_id' => $bancaPropia->id]);
        $bancaAjena = Banca::factory()->create(['master_id' => $master->id]);

        $usuarioPropio = $this->usuarioConOperador($grupoPropio, 'grupo');
        $usuarioAjeno = $this->usuarioConOperador($bancaAjena, 'banca');

        $response = $this->actingAs($super, 'sanctum')
            ->getJson('/api/v1/users?banca_id='.$bancaPropia->id);

        $response->assertOk();

        $emails = collect($response->json())->pluck('email');

        $this->assertTrue($emails->contains($usuarioPropio->email));
        $this->assertFalse($emails->contains($usuarioAjeno->email));
    }

    public function test_alta_crea_el_operador_activo_del_primer_usuario_de_la_entidad(): void
    {
        $super = User::factory()->withRole('super_master')->create();
        $superEntity = $this->superEntityFor($super);
        $master = Master::factory()->create(['super_master_id' => $superEntity->id]);
        $banca = Banca::factory()->create(['master_id' => $master->id]);

        $response = $this->actingAs($super, 'sanctum')->postJson('/api/v1/users', [
            'user_name' => 'Banca Nueva',
            'user_email' => 'banca-nueva@test.com',
            'user_password' => 'password123',
            'role' => 'banca',
            'banca_id' => $banca->id,
        ]);

        $response->assertStatus(201)
            ->assertJsonPath('banca_id', $banca->id);

        $creado = User::where('email', 'banca-nueva@test.com')->firstOrFail();

        $this->assertDatabaseHas('operadores', [
            'user_id' => $creado->id,
            'entidad_tipo' => 'banca',
            'entidad_id' => $banca->id,
            'active' => true,
        ]);
    }

    public function test_alta_rechaza_un_segundo_usuario_para_una_entidad_con_operador_sin_mutar(): void
    {
        $super = User::factory()->withRole('super_master')->create();
        $superEntity = $this->superEntityFor($super);
        $master = Master::factory()->create(['super_master_id' => $superEntity->id]);
        $banca = Banca::factory()->create(['master_id' => $master->id]);

        $this->usuarioConOperador($banca, 'banca', 'incumbente@test.com');

        $operadoresAntes = Operador::query()->count();
        $usuariosAntes = User::query()->count();

        $response = $this->actingAs($super, 'sanctum')->postJson('/api/v1/users', [
            'user_name' => 'Banca Adicional',
            'user_email' => 'banca-adicional@test.com',
            'user_password' => 'password123',
            'role' => 'banca',
            'banca_id' => $banca->id,
        ]);

        $response->assertStatus(422)
            ->assertJsonStructure(['message', 'errors' => ['operador']]);

        $this->assertDatabaseMissing('users', ['email' => 'banca-adicional@test.com']);
        $this->assertSame($usuariosAntes, User::query()->count());
        $this->assertSame($operadoresAntes, Operador::query()->count());
    }

    public function test_edicion_mueve_el_operador_a_la_nueva_entidad(): void
    {
        $super = User::factory()->withRole('super_master')->create();
        $superEntity = $this->superEntityFor($super);
        $master = Master::factory()->create(['super_master_id' => $superEntity->id]);

        $bancaOrigen = Banca::factory()->create(['master_id' => $master->id]);
        $bancaDestino = Banca::factory()->create(['master_id' => $master->id]);
        $usuario = $this->usuarioConOperador($bancaOrigen, 'banca');

        $response = $this->actingAs($super, 'sanctum')->putJson('/api/v1/users/'.$usuario->id, [
            'banca_id' => $bancaDestino->id,
        ]);

        $response->assertOk()
            ->assertJsonPath('banca_id', $bancaDestino->id);

        $this->assertDatabaseHas('operadores', [
            'user_id' => $usuario->id,
            'entidad_tipo' => 'banca',
            'entidad_id' => $bancaDestino->id,
            'active' => true,
        ]);

        $this->assertDatabaseMissing('operadores', [
            'user_id' => $usuario->id,
            'entidad_id' => $bancaOrigen->id,
            'active' => true,
        ]);
    }

    /**
     * @return array{0: Banca, 1: Grupo, 2: Agencia, 3: Taquilla}
     */
    private function cadena(): array
    {
        $super = User::factory()->withRole('super_master')->create();
        $superEntity = $this->superEntityFor($super);
        $master = Master::factory()->create(['super_master_id' => $superEntity->id]);
        $banca = Banca::factory()->create(['master_id' => $master->id]);
        $grupo = Grupo::factory()->create(['banca_id' => $banca->id]);
        $agencia = Agencia::factory()->create(['grupo_id' => $grupo->id]);
        $taquilla = Taquilla::factory()->create([
            'grupo_id' => $grupo->id,
            'agencia_id' => $agencia->id,
        ]);

        return [$banca, $grupo, $agencia, $taquilla];
    }

    private function usuarioConOperador(
        object $entidad,
        string $tipo,
        ?string $email = null,
    ): User {
        $user = User::factory()->withRole($tipo)->create([
            'email' => $email ?? $tipo.'-'.uniqid().'@test.com',
        ]);

        Operador::query()->create([
            'user_id' => $user->id,
            'entidad_tipo' => $tipo,
            'entidad_id' => $entidad->id,
            'active' => true,
        ]);

        return $user->fresh();
    }
}
