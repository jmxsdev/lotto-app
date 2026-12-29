<?php

namespace Tests\Feature;

use App\Models\Agencia;
use App\Models\Banca;
use App\Models\Grupo;
use App\Models\Juego;
use App\Models\JuegoLimite;
use App\Models\Taquilla;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * PR 5 — juego-limites.
 *
 * GET /api/v1/limites/{juego} acepta el filtro genérico entidad_tipo/entidad_id manteniendo
 * el alcance jerárquico. DELETE /api/v1/limites/{limite} elimina con 404 para
 * inexistentes y autorización jerárquica (banca solo su banca).
 */
class LimitesApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    private function superUser(): User
    {
        $super = User::where('email', 'super@lotto.com')->first();
        $super->assignRole('super_master');

        return $super;
    }

    private function masterUser(): User
    {
        $master = User::where('email', 'master@lotto.com')->first();
        $master->assignRole('master');
        // F2: el master administra la banca sembrada (ya no es global)
        Banca::where('code', 'BT001')->update(['master_id' => $this->masterEntityFor($master)->id]);

        return $master;
    }

    private function bancaUser(): User
    {
        $user = User::where('email', 'banca@lotto.com')->first();
        $user->assignRole('banca');

        return $user;
    }

    private function grupoUser(): User
    {
        $user = User::where('email', 'grupo@lotto.com')->first();
        $user->assignRole('grupo');

        return $user;
    }

    private function bancaSeeded(): Banca
    {
        return Banca::where('code', 'BT001')->first();
    }

    private function grupoSeeded(): Grupo
    {
        return Grupo::where('code', 'GT001')->first();
    }

    private function taquillaSeeded(): Taquilla
    {
        return Taquilla::where('code', 'TT001')->first();
    }

    /**
     * Juego nuevo sin límites sembrados, para aislar los filtros.
     */
    private function juegoNuevo(): Juego
    {
        return Juego::create([
            'name' => 'Juego Filtros',
            'slug' => 'juego-filtros-'.uniqid(),
            'type' => 'animalitos',
            'active' => true,
        ]);
    }

    private function crearLimite(Juego $juego, array $overrides = []): JuegoLimite
    {
        return JuegoLimite::create(array_merge([
            'juego_id' => $juego->id,
            'entidad_tipo' => 'banca',
            'entidad_id' => $this->bancaSeeded()->id,
            'moneda' => 'bs',
            'limite_maximo' => 100,
        ], $overrides));
    }

    // ==================================================
    // FILTROS EN GET /limites/{juego}
    // ==================================================

    public function test_get_limites_filtra_por_grupo()
    {
        $juego = $this->juegoNuevo();
        $grupo = $this->grupoSeeded();

        // Límite a nivel banca (no debe aparecer)
        $this->crearLimite($juego);

        // Límite del grupo X
        $this->crearLimite($juego, ['entidad_tipo' => 'grupo', 'entidad_id' => $grupo->id, 'limite_maximo' => 50]);

        // Límite de otro grupo de la misma banca (no debe aparecer)
        $otroGrupo = Grupo::create(['name' => 'Otro Grupo', 'code' => 'OGF01', 'banca_id' => $grupo->banca_id, 'created_by' => $this->superUser()->id]);
        $this->crearLimite($juego, ['entidad_tipo' => 'grupo', 'entidad_id' => $otroGrupo->id, 'limite_maximo' => 25]);

        $response = $this->actingAs($this->masterUser(), 'sanctum')
            ->getJson('/api/v1/limites/'.$juego->id.'?entidad_tipo=grupo&entidad_id='.$grupo->id);

        $response->assertStatus(200);

        $ids = collect($response->json())->pluck('entidad_id')->all();

        $this->assertEquals([$grupo->id], $ids);
    }

    public function test_get_limites_filtra_por_taquilla()
    {
        $juego = $this->juegoNuevo();
        $grupo = $this->grupoSeeded();
        $taquilla = $this->taquillaSeeded();

        // Límite a nivel grupo (no debe aparecer)
        $this->crearLimite($juego, ['entidad_tipo' => 'grupo', 'entidad_id' => $grupo->id, 'limite_maximo' => 50]);

        // Límite de la taquilla Y
        $this->crearLimite($juego, [
            'entidad_tipo' => 'taquilla',
            'entidad_id' => $taquilla->id,
            'limite_maximo' => 10,
        ]);

        // Límite de otra taquilla del mismo grupo (no debe aparecer)
        $otraTaquilla = Taquilla::create([
            'name' => 'Otra Agencia',
            'code' => 'OTF01',
            'grupo_id' => $grupo->id,
            'activation_code' => 'OTF01-CODE',
            'active' => true,
            'created_by' => $this->superUser()->id,
        ]);
        $this->crearLimite($juego, ['entidad_tipo' => 'taquilla', 'entidad_id' => $otraTaquilla->id, 'limite_maximo' => 5]);

        $response = $this->actingAs($this->masterUser(), 'sanctum')
            ->getJson('/api/v1/limites/'.$juego->id.'?entidad_tipo=taquilla&entidad_id='.$taquilla->id);

        $response->assertStatus(200);

        $ids = collect($response->json())->pluck('entidad_id')->all();

        $this->assertEquals([$taquilla->id], $ids);
    }

    public function test_limites_filtro_banca_id_retorna_solo_esa_banca()
    {
        $juego = $this->juegoNuevo();
        $banca = $this->bancaSeeded();

        // Límite de la banca sembrada (debe aparecer)
        $this->crearLimite($juego, ['limite_maximo' => 100]);

        // Límite de otra banca (no debe aparecer)
        $otraBanca = Banca::create(['master_id' => $this->masterAjenoId(), 'name' => 'Banca Ajena F', 'code' => 'BAF01', 'created_by' => $this->superUser()->id]);
        $this->crearLimite($juego, ['entidad_tipo' => 'banca', 'entidad_id' => $otraBanca->id, 'limite_maximo' => 25]);

        $response = $this->actingAs($this->superUser(), 'sanctum')
            ->getJson('/api/v1/limites/'.$juego->id.'?entidad_tipo=banca&entidad_id='.$banca->id);

        $response->assertStatus(200);

        $ids = collect($response->json())->pluck('entidad_id')->all();

        $this->assertEquals([$banca->id], $ids);
    }

    public function test_limites_filtro_banca_id_banca_no_ve_otra()
    {
        $juego = $this->juegoNuevo();

        // Límite de una banca ajena (la del usuario banca@lotto.com es BT001)
        $otraBanca = Banca::create(['master_id' => $this->masterAjenoId(), 'name' => 'Banca Ajena G', 'code' => 'BAG01', 'created_by' => $this->superUser()->id]);
        $this->crearLimite($juego, ['entidad_tipo' => 'banca', 'entidad_id' => $otraBanca->id, 'limite_maximo' => 25]);

        // El filtro no puede ampliar el alcance: un usuario banca no ve límites de otra banca
        $response = $this->actingAs($this->bancaUser(), 'sanctum')
            ->getJson('/api/v1/limites/'.$juego->id.'?entidad_tipo=banca&entidad_id='.$otraBanca->id);

        $response->assertStatus(200);
        $this->assertEmpty($response->json());
    }

    public function test_limites_filtro_invalido_422()
    {
        $juego = $this->juegoNuevo();

        $response = $this->actingAs($this->masterUser(), 'sanctum')
            ->getJson('/api/v1/limites/'.$juego->id.'?banca_id=999999');

        $response->assertStatus(422);
        $this->assertStringContainsString('ya no se aceptan', $response->getContent());
    }

    public function test_get_limites_con_filtro_respeta_el_alcance_jerarquico()
    {
        $juego = $this->juegoNuevo();
        $grupo = $this->grupoSeeded();

        // Límite del grupo del usuario grupo@lotto.com
        $this->crearLimite($juego, ['entidad_tipo' => 'grupo', 'entidad_id' => $grupo->id, 'limite_maximo' => 50]);

        // Otro grupo de la misma banca
        $otroGrupo = Grupo::create(['name' => 'Grupo Ajeno', 'code' => 'OGF02', 'banca_id' => $grupo->banca_id, 'created_by' => $this->superUser()->id]);
        $this->crearLimite($juego, ['entidad_tipo' => 'grupo', 'entidad_id' => $otroGrupo->id, 'limite_maximo' => 25]);

        // El filtro no puede ampliar el alcance: un grupo no ve límites de otro grupo
        $response = $this->actingAs($this->grupoUser(), 'sanctum')
            ->getJson('/api/v1/limites/'.$juego->id.'?entidad_tipo=grupo&entidad_id='.$otroGrupo->id);

        $response->assertStatus(200);
        $this->assertEmpty($response->json());
    }

    public function test_get_limites_rechaza_filtro_con_grupo_inexistente()
    {
        $juego = $this->juegoNuevo();

        $response = $this->actingAs($this->masterUser(), 'sanctum')
            ->getJson('/api/v1/limites/'.$juego->id.'?grupo_id=999999');

        $response->assertStatus(422);
        $this->assertStringContainsString('ya no se aceptan', $response->getContent());
    }

    public function test_get_limites_ignora_agencia_id()
    {
        $juego = $this->juegoNuevo();
        $banca = $this->bancaSeeded();

        // Fila en la banca sembrada: debe aparecer SIEMPRE (agencia_id se ignora)
        $this->crearLimite($juego, ['limite_maximo' => 100]);

        $agencia = Agencia::where('code', 'LT001')->first();
        $this->assertNotNull($agencia, 'La agencia LT001 debe existir en el seeder.');

        $response = $this->actingAs($this->masterUser(), 'sanctum')
            ->getJson('/api/v1/limites/'.$juego->id.'?entidad_tipo=banca&entidad_id='.$banca->id.'&agencia_id='.$agencia->id);

        // Hoy: 500 (juego_limites no tiene columna agencia_id). Fix: 200 sin filtrar.
        $response->assertStatus(200);

        $ids = collect($response->json())->pluck('entidad_id')->all();
        $this->assertEquals([$banca->id], $ids);
    }

    public function test_get_limites_agencia_id_inexistente_es_ignorado()
    {
        $juego = $this->juegoNuevo();
        $banca = $this->bancaSeeded();
        $this->crearLimite($juego, ['limite_maximo' => 100]);

        $response = $this->actingAs($this->masterUser(), 'sanctum')
            ->getJson('/api/v1/limites/'.$juego->id.'?entidad_tipo=banca&entidad_id='.$banca->id.'&agencia_id=999999');

        // Hoy: 422 (exists:agencias,id). Fix: 200 ignorado.
        $response->assertStatus(200);

        $ids = collect($response->json())->pluck('entidad_id')->all();
        $this->assertEquals([$banca->id], $ids);
    }

    // ==================================================
    // CAMPOS DORMIDOS — fraccion / limite_tiempo (WU1)
    // ==================================================

    public function test_put_persiste_limite_tiempo_e_ignora_fraccion()
    {
        $juego = $this->juegoNuevo();
        $banca = $this->bancaSeeded();

        $response = $this->actingAs($this->masterUser(), 'sanctum')
            ->putJson('/api/v1/limites/'.$juego->id, [
                'entidad_tipo' => 'banca',
                'entidad_id' => $banca->id,
                'moneda' => 'bs',
                'limite_maximo' => 500,
                'fraccion' => true,
                'limite_tiempo' => 30,
            ]);

        $response->assertSuccessful();
        // `fraccion` sigue dormido; `limite_tiempo` ya es un límite real.
        $this->assertArrayNotHasKey('fraccion', $response->json());
        $this->assertSame(30, (int) $response->json('limite_tiempo'));

        $limite = JuegoLimite::where('juego_id', $juego->id)
            ->where('entidad_tipo', 'banca')
            ->where('entidad_id', $banca->id)
            ->where('moneda', 'bs')
            ->first();

        $this->assertNotNull($limite);
        $this->assertSame(500.0, (float) $limite->limite_maximo);
        $this->assertFalse((bool) $limite->fraccion);
        $this->assertSame(30, (int) $limite->limite_tiempo);
    }

    public function test_get_limites_legacy_expone_limite_tiempo_y_oculta_fraccion()
    {
        $juego = $this->juegoNuevo();
        $this->crearLimite($juego, ['limite_maximo' => 100, 'fraccion' => true, 'limite_tiempo' => 30]);

        $response = $this->actingAs($this->masterUser(), 'sanctum')
            ->getJson('/api/v1/limites/'.$juego->id.'?entidad_tipo=banca&entidad_id='.$this->bancaSeeded()->id);

        $response->assertStatus(200);

        $this->assertNotEmpty($response->json());
        $this->assertArrayNotHasKey('fraccion', $response->json()[0]);
        $this->assertSame(30, (int) $response->json()[0]['limite_tiempo']);
    }

    // ==================================================
    // DELETE /limites/{limite}
    // ==================================================

    public function test_delete_elimina_el_limite()
    {
        $juego = $this->juegoNuevo();
        $limite = $this->crearLimite($juego, ['entidad_tipo' => 'grupo', 'entidad_id' => $this->grupoSeeded()->id]);

        $response = $this->actingAs($this->masterUser(), 'sanctum')
            ->deleteJson('/api/v1/limites/'.$limite->id, ['reason_code' => 'business_decision']);

        $response->assertStatus(200)
            ->assertJson(['message' => 'Límite eliminado correctamente.']);

        $this->assertDatabaseMissing('juego_limites', ['id' => $limite->id]);
    }

    public function test_delete_sin_motivo_responde_422_y_conserva_el_limite()
    {
        $juego = $this->juegoNuevo();
        $limite = $this->crearLimite($juego, ['entidad_tipo' => 'grupo', 'entidad_id' => $this->grupoSeeded()->id]);

        $this->actingAs($this->masterUser(), 'sanctum')
            ->deleteJson('/api/v1/limites/'.$limite->id)
            ->assertStatus(422)
            ->assertJsonValidationErrors('reason_code');

        $this->assertDatabaseHas('juego_limites', ['id' => $limite->id]);
    }

    public function test_delete_con_motivo_invalido_responde_422_y_conserva_el_limite()
    {
        $juego = $this->juegoNuevo();
        $limite = $this->crearLimite($juego, ['entidad_tipo' => 'grupo', 'entidad_id' => $this->grupoSeeded()->id]);

        $this->actingAs($this->masterUser(), 'sanctum')
            ->deleteJson('/api/v1/limites/'.$limite->id, ['reason_code' => 'not_a_reason'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('reason_code');

        $this->assertDatabaseHas('juego_limites', ['id' => $limite->id]);
    }

    public function test_delete_limite_inexistente_responde_404()
    {
        $response = $this->actingAs($this->masterUser(), 'sanctum')
            ->deleteJson('/api/v1/limites/999999');

        $response->assertStatus(404);
    }

    public function test_banca_puede_eliminar_limite_de_su_banca()
    {
        $juego = $this->juegoNuevo();
        $limite = $this->crearLimite($juego);

        $response = $this->actingAs($this->bancaUser(), 'sanctum')
            ->deleteJson('/api/v1/limites/'.$limite->id, ['reason_code' => 'business_decision']);

        $response->assertStatus(200);

        $this->assertDatabaseMissing('juego_limites', ['id' => $limite->id]);
    }

    public function test_banca_no_puede_eliminar_limite_de_otra_banca()
    {
        $juego = $this->juegoNuevo();
        $otraBanca = Banca::create(['master_id' => $this->masterAjenoId(), 'name' => 'Banca Ajena', 'code' => 'BAL01', 'created_by' => $this->superUser()->id]);
        $limite = $this->crearLimite($juego, ['entidad_tipo' => 'banca', 'entidad_id' => $otraBanca->id]);

        $response = $this->actingAs($this->bancaUser(), 'sanctum')
            ->deleteJson('/api/v1/limites/'.$limite->id);

        $response->assertStatus(403);

        $this->assertDatabaseHas('juego_limites', ['id' => $limite->id]);
    }

    public function test_grupo_no_puede_eliminar_limites_de_otro_grupo()
    {
        $juego = $this->juegoNuevo();
        $grupo = $this->grupoSeeded();
        $otroGrupo = Grupo::create(['name' => 'Grupo Ajeno D', 'code' => 'OGD01', 'banca_id' => $grupo->banca_id, 'created_by' => $this->superUser()->id]);
        $limite = $this->crearLimite($juego, ['entidad_tipo' => 'grupo', 'entidad_id' => $otroGrupo->id]);

        $response = $this->actingAs($this->grupoUser(), 'sanctum')
            ->deleteJson('/api/v1/limites/'.$limite->id);

        $response->assertStatus(403);

        $this->assertDatabaseHas('juego_limites', ['id' => $limite->id]);
    }
}
