<?php

namespace Tests\Feature;

use App\Models\Banca;
use App\Models\Grupo;
use App\Models\Juego;
use App\Models\JuegoLimite;
use App\Models\Master;
use App\Models\Taquilla;
use App\Models\TipoJuego;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * F3b S1 — mutaciones acotadas al árbol del super (T1/W1).
 *
 * - DELETE /limites/{limite}: el super solo elimina límites de su árbol y
 *   fail-closed sin operador activo (403, fila intacta).
 * - POST /bancas y PUT /bancas/{id}: `master_id` fuera del árbol del super
 *   (o super sin operador) ⇒ 403.
 * - POST /users con role=master queda 403 siempre (Ajuste 6, hasta F4).
 * - PUT /limites/{juego}: la autorización corre ANTES de la validación de
 *   schema (un payload fuera de alcance recibe 403, nunca 422 de schema).
 */
final class F3bFixAlcanceMutationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    private function superSembrado(): User
    {
        return User::where('email', 'super@lotto.com')->firstOrFail();
    }

    private function superSinOperador(): User
    {
        return User::factory()->withRole('super_master')->create([
            'email' => 'super-sin-op@test.com',
        ]);
    }

    /**
     * Árbol B: un super distinto con master, banca y grupo propios.
     *
     * @return array{super: User, master: Master, banca: Banca, grupo: Grupo}
     */
    private function arbolB(): array
    {
        $super = User::factory()->withRole('super_master')->create([
            'email' => 'super-b-mut@test.com',
        ]);
        $entidad = $this->superEntityFor($super);
        $master = Master::factory()->create(['super_master_id' => $entidad->id]);
        $banca = Banca::factory()->create(['master_id' => $master->id, 'code' => 'MUTB']);
        $grupo = Grupo::factory()->create(['banca_id' => $banca->id, 'code' => 'MUTG']);

        return compact('super', 'master', 'banca', 'grupo');
    }

    /**
     * @return array{master: Master, banca: Banca}
     */
    private function masterDelArbol(User $super): array
    {
        $entidad = $super->operador?->entidad;
        $master = Master::factory()->create(['super_master_id' => $entidad->id]);
        $banca = Banca::factory()->create(['master_id' => $master->id, 'code' => 'MUT-'.$master->id]);

        return compact('master', 'banca');
    }

    private function juegoConSchema(string $slug): Juego
    {
        $tipo = TipoJuego::where('codigo', 'animalitos')->firstOrFail();

        return Juego::firstOrCreate(
            ['slug' => $slug],
            ['name' => 'Juego Mutación Alcance', 'type' => 'animalitos', 'tipo_id' => $tipo->id, 'active' => true],
        );
    }

    private function limiteDe(Banca $banca, Juego $juego): JuegoLimite
    {
        return JuegoLimite::create([
            'juego_id' => $juego->id,
            'banca_id' => $banca->id,
            'grupo_id' => null,
            'taquilla_id' => null,
            'moneda' => 'bs',
            'limite_maximo' => 100,
        ]);
    }

    // ==================================================
    // DELETE /limites/{limite}
    // ==================================================

    public function test_super_no_elimina_limite_de_banca_ajena(): void
    {
        $juego = $this->juegoConSchema('juego-mut-delete');
        $arbolB = $this->arbolB();
        $limite = $this->limiteDe($arbolB['banca'], $juego);

        $this->actingAs($this->superSembrado(), 'sanctum')
            ->deleteJson('/api/v1/limites/'.$limite->id, ['reason_code' => 'business_decision'])
            ->assertStatus(403);

        $this->assertDatabaseHas('juego_limites', ['id' => $limite->id]);
    }

    public function test_super_sin_operador_no_elimina_limite(): void
    {
        $juego = $this->juegoConSchema('juego-mut-sinop');
        $banca = Banca::where('code', 'BT001')->firstOrFail();
        $limite = $this->limiteDe($banca, $juego);

        $this->actingAs($this->superSinOperador(), 'sanctum')
            ->deleteJson('/api/v1/limites/'.$limite->id, ['reason_code' => 'business_decision'])
            ->assertStatus(403);

        $this->assertDatabaseHas('juego_limites', ['id' => $limite->id]);
    }

    public function test_super_elimina_limite_de_su_propio_arbol(): void
    {
        $juego = $this->juegoConSchema('juego-mut-propio');
        $banca = Banca::where('code', 'BT001')->firstOrFail();
        $limite = $this->limiteDe($banca, $juego);

        $this->actingAs($this->superSembrado(), 'sanctum')
            ->deleteJson('/api/v1/limites/'.$limite->id, ['reason_code' => 'business_decision'])
            ->assertStatus(200)
            ->assertJson(['message' => 'Límite eliminado correctamente.']);

        $this->assertDatabaseMissing('juego_limites', ['id' => $limite->id]);
    }

    // ==================================================
    // POST /bancas
    // ==================================================

    public function test_store_banca_rechaza_master_ajeno(): void
    {
        $arbolB = $this->arbolB();

        $this->actingAs($this->superSembrado(), 'sanctum')
            ->postJson('/api/v1/bancas', [
                'name' => 'Banca Mut Ajena',
                'code' => 'BMUTAJ',
                'master_id' => $arbolB['master']->id,
                'user_name' => 'Operador Banca',
                'user_email' => 'banca-mut-ajena@test.com',
                'user_password' => 'password123',
            ])
            ->assertStatus(403);

        $this->assertDatabaseMissing('bancas', ['code' => 'BMUTAJ']);
        $this->assertDatabaseMissing('users', ['email' => 'banca-mut-ajena@test.com']);
    }

    public function test_store_banca_rechaza_super_sin_operador(): void
    {
        $this->actingAs($this->superSinOperador(), 'sanctum')
            ->postJson('/api/v1/bancas', [
                'name' => 'Banca Sin Operador',
                'code' => 'BMUTSO',
                'user_name' => 'Operador Banca',
                'user_email' => 'banca-mut-sinop@test.com',
                'user_password' => 'password123',
            ])
            ->assertStatus(403);

        $this->assertDatabaseMissing('bancas', ['code' => 'BMUTSO']);
    }

    public function test_store_banca_acepta_master_del_arbol(): void
    {
        $propio = $this->masterDelArbol($this->superSembrado());

        $this->actingAs($this->superSembrado(), 'sanctum')
            ->postJson('/api/v1/bancas', [
                'name' => 'Banca Mut Propia',
                'code' => 'BMUTPR',
                'master_id' => $propio['master']->id,
                'user_name' => 'Operador Banca',
                'user_email' => 'banca-mut-propia@test.com',
                'user_password' => 'password123',
            ])
            ->assertStatus(201)
            ->assertJsonPath('banca.master_id', $propio['master']->id);

        $this->assertDatabaseHas('bancas', ['code' => 'BMUTPR', 'master_id' => $propio['master']->id]);
    }

    // ==================================================
    // PUT /bancas/{id}
    // ==================================================

    public function test_update_banca_a_master_ajeno_es_403_y_conserva_master_id(): void
    {
        $super = $this->superSembrado();
        $propia = $this->masterDelArbol($super);
        $ajena = $this->arbolB();
        $banca = Banca::factory()->create(['master_id' => $propia['master']->id, 'active' => true, 'code' => 'BMUTU']);

        $this->actingAs($super, 'sanctum')
            ->putJson('/api/v1/bancas/'.$banca->id, ['master_id' => $ajena['master']->id])
            ->assertStatus(403);

        $this->assertSame($propia['master']->id, $banca->fresh()->master_id);
    }

    public function test_update_banca_a_master_del_arbol_sigue_200(): void
    {
        $super = $this->superSembrado();
        $origen = $this->masterDelArbol($super);
        $destino = $this->masterDelArbol($super);
        $banca = Banca::factory()->create(['master_id' => $origen['master']->id, 'active' => true, 'code' => 'BMUTOK']);

        $this->actingAs($super, 'sanctum')
            ->putJson('/api/v1/bancas/'.$banca->id, ['master_id' => $destino['master']->id])
            ->assertStatus(200)
            ->assertJsonPath('master_id', $destino['master']->id);
    }

    // ==================================================
    // POST /users role=master (Ajuste 6)
    // ==================================================

    public function test_post_users_role_master_con_banca_del_arbol_es_403(): void
    {
        $super = $this->superSembrado();
        $banca = Banca::where('code', 'BT001')->firstOrFail();

        $this->actingAs($super, 'sanctum')
            ->postJson('/api/v1/users', [
                'user_name' => 'Master Mut',
                'user_email' => 'master-mut@test.com',
                'user_password' => 'password123',
                'role' => 'master',
                'banca_id' => $banca->id,
            ])
            ->assertStatus(403);

        $this->assertDatabaseMissing('users', ['email' => 'master-mut@test.com']);
        $this->assertDatabaseMissing('masters', ['name' => 'Master Mut']);
    }

    public function test_post_users_role_taquilla_del_arbol_sigue_201(): void
    {
        $super = $this->superSembrado();
        $taquilla = Taquilla::where('code', 'TT001')->firstOrFail();

        $this->actingAs($super, 'sanctum')
            ->postJson('/api/v1/users', [
                'user_name' => 'Taquilla Mut',
                'user_email' => 'taquilla-mut@test.com',
                'user_password' => 'password123',
                'role' => 'taquilla',
                'taquilla_id' => $taquilla->id,
            ])
            ->assertStatus(201)
            ->assertJsonPath('role', 'taquilla');
    }

    // ==================================================
    // PUT /limites/{juego}: autorización antes que schema
    // ==================================================

    public function test_put_limites_banca_ajena_es_403_antes_de_validar_schema(): void
    {
        $juego = $this->juegoConSchema('juego-mut-put');
        $arbolB = $this->arbolB();

        // `limite_inventado` no está en el schema de animalitos: si la
        // validación de schema corriera primero, la respuesta sería 422.
        $this->actingAs($this->superSembrado(), 'sanctum')
            ->putJson('/api/v1/limites/'.$juego->id, [
                'banca_id' => $arbolB['banca']->id,
                'moneda' => 'bs',
                'limite_inventado' => 5,
                'reason_code' => 'business_decision',
            ])
            ->assertStatus(403);
    }
}
