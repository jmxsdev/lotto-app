<?php

namespace Tests\Feature;

use App\Models\Agencia;
use App\Models\Banca;
use App\Models\Grupo;
use App\Models\Master;
use App\Models\Taquilla;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * D-02 — super_master acotado a su árbol.
 *
 * Dos árboles completos (super A sembrado y super B creado en el test). Cada
 * super ve y gestiona solo su subárbol; un super sin operador no ve nada.
 */
final class SuperAlcanceTest extends TestCase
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

    /**
     * @return array{super: User, banca: Banca, grupo: Grupo, agencia: Agencia, taquilla: Taquilla, usuario: User}
     */
    private function arbolB(): array
    {
        $super = User::factory()->withRole('super_master')->create([
            'email' => 'super-b@test.com',
        ]);
        $superEntity = $this->superEntityFor($super);

        $master = Master::factory()->create(['super_master_id' => $superEntity->id]);
        $banca = Banca::factory()->create(['master_id' => $master->id, 'code' => 'B-B']);
        $grupo = Grupo::factory()->create(['banca_id' => $banca->id, 'code' => 'G-B']);
        $agencia = Agencia::factory()->create(['grupo_id' => $grupo->id, 'code' => 'A-B']);
        $taquilla = Taquilla::factory()->create([
            'grupo_id' => $grupo->id,
            'agencia_id' => $agencia->id,
            'code' => 'T-B',
        ]);

        $usuario = User::factory()->withRole('taquilla')->create([
            'banca_id' => $banca->id,
            'grupo_id' => $grupo->id,
            'agencia_id' => $agencia->id,
            'taquilla_id' => $taquilla->id,
            'email' => 'taquilla-b@test.com',
        ]);

        return compact('super', 'banca', 'grupo', 'agencia', 'taquilla', 'usuario');
    }

    private function idsDe(User $actor, string $recurso): array
    {
        $response = $this->actingAs($actor, 'sanctum')->getJson('/api/v1/'.$recurso);

        $response->assertOk();

        $payload = $response->json();
        $items = isset($payload['data']) && is_array($payload['data'])
            ? $payload['data']
            : $payload;

        return collect($items)->pluck('id')->all();
    }

    public function test_super_sembrado_solo_lista_su_arbol(): void
    {
        $super = $this->superSembrado();
        $arbolB = $this->arbolB();

        $bancaSembrada = Banca::where('code', 'BT001')->firstOrFail();

        $this->assertContains($bancaSembrada->id, $this->idsDe($super, 'bancas'));
        $this->assertNotContains($arbolB['banca']->id, $this->idsDe($super, 'bancas'));
        $this->assertNotContains($arbolB['grupo']->id, $this->idsDe($super, 'grupos'));
        $this->assertNotContains($arbolB['agencia']->id, $this->idsDe($super, 'agencias'));
        $this->assertNotContains($arbolB['taquilla']->id, $this->idsDe($super, 'taquillas'));
    }

    public function test_super_no_accede_al_detalle_de_otro_arbol(): void
    {
        $super = $this->superSembrado();
        $arbolB = $this->arbolB();

        $this->actingAs($super, 'sanctum')
            ->getJson('/api/v1/bancas/'.$arbolB['banca']->id)
            ->assertForbidden();

        $this->actingAs($arbolB['super'], 'sanctum')
            ->getJson('/api/v1/bancas/'.Banca::where('code', 'BT001')->value('id'))
            ->assertForbidden();
    }

    public function test_super_solo_lista_usuarios_de_su_arbol(): void
    {
        $super = $this->superSembrado();
        $arbolB = $this->arbolB();

        $emails = collect($this->actingAs($super, 'sanctum')->getJson('/api/v1/users')->json())
            ->pluck('email')
            ->all();

        $this->assertContains('banca@lotto.com', $emails);
        $this->assertNotContains($arbolB['usuario']->email, $emails);
        $this->assertNotContains($arbolB['super']->email, $emails);
    }

    public function test_super_de_arbol_b_solo_ve_su_arbol(): void
    {
        $arbolB = $this->arbolB();

        $bancas = $this->idsDe($arbolB['super'], 'bancas');

        $this->assertContains($arbolB['banca']->id, $bancas);
        $this->assertNotContains((int) Banca::where('code', 'BT001')->value('id'), $bancas);

        $emails = collect($this->actingAs($arbolB['super'], 'sanctum')
            ->getJson('/api/v1/users')
            ->json())
            ->pluck('email')
            ->all();

        $this->assertContains($arbolB['usuario']->email, $emails);
        $this->assertNotContains('banca@lotto.com', $emails);
    }

    public function test_super_sin_operador_no_ve_nada(): void
    {
        $sinArbol = User::factory()->withRole('super_master')->create([
            'email' => 'super-sin-arbol@test.com',
        ]);

        $this->assertSame([], $this->idsDe($sinArbol, 'bancas'));
        $this->assertSame([], $this->idsDe($sinArbol, 'grupos'));
        $this->assertSame([], $this->idsDe($sinArbol, 'agencias'));
        $this->assertSame([], $this->idsDe($sinArbol, 'taquillas'));

        $this->actingAs($sinArbol, 'sanctum')
            ->getJson('/api/v1/users')
            ->assertOk()
            ->assertJsonCount(0);
    }
}
