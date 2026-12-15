<?php

namespace Tests\Feature;

use App\Models\Agencia;
use App\Models\Banca;
use App\Models\Grupo;
use App\Models\Juego;
use App\Models\JuegoLimite;
use App\Models\Master;
use App\Models\SuperMaster;
use App\Models\Taquilla;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Auditoría externa A3 — restrictividad por campo contra toda la cadena de
 * ancestros: cada campo toma el valor no nulo del ancestro más cercano, sin
 * cortar la búsqueda en una fila intermedia que solo tenga otro campo.
 */
final class R4LimitesAuditoriaTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    private function superUser(): User
    {
        return User::where('email', 'super@lotto.com')->firstOrFail();
    }

    private function juego(): Juego
    {
        return Juego::where('slug', 'lotto-activo')->firstOrFail();
    }

    /**
     * @return array{super: SuperMaster, master: Master, banca: Banca, grupo: Grupo, agencia: Agencia, taquilla: Taquilla}
     */
    private function arbol(): array
    {
        $super = SuperMaster::firstOrFail();
        $master = Master::where('super_master_id', $super->id)->firstOrFail();
        $banca = Banca::where('code', 'BT001')->firstOrFail();
        $grupo = Grupo::where('code', 'GT001')->firstOrFail();
        $agencia = Agencia::where('code', 'LT001')->firstOrFail();
        $taquilla = Taquilla::where('code', 'TT001')->firstOrFail();

        $banca->update(['master_id' => $master->id]);
        $grupo->update(['banca_id' => $banca->id]);
        $agencia->update(['grupo_id' => $grupo->id]);
        $taquilla->update([
            'grupo_id' => $grupo->id,
            'agencia_id' => $agencia->id,
            'active' => true,
        ]);

        return compact('super', 'master', 'banca', 'grupo', 'agencia', 'taquilla');
    }

    private function crearLimite(Juego $juego, string $tipo, int $entidadId, array $valores): JuegoLimite
    {
        return JuegoLimite::updateOrCreate(
            [
                'juego_id' => $juego->id,
                'entidad_tipo' => $tipo,
                'entidad_id' => $entidadId,
                'moneda' => 'bs',
            ],
            $valores,
        );
    }

    private function limpiarLimites(Juego $juego): void
    {
        JuegoLimite::where('juego_id', $juego->id)->delete();
    }

    public function test_restrictividad_maximo_usa_el_ancestro_mas_cercano_con_valor_no_nulo(): void
    {
        $arbol = $this->arbol();
        $juego = $this->juego();
        $this->limpiarLimites($juego);
        $super = $this->superUser();

        // El ancestro más cercano (master) tiene fila pero su max es null:
        // el techo efectivo debe seguir siendo el max 100 del super.
        $this->crearLimite($juego, 'super_master', (int) $arbol['super']->id, [
            'limite_maximo' => 100,
        ]);
        $this->crearLimite($juego, 'master', (int) $arbol['master']->id, [
            'limite_minimo' => 10,
            'limite_maximo' => null,
        ]);

        $response = $this->actingAs($super, 'sanctum')
            ->putJson('/api/v1/limites/'.$juego->id, [
                'entidad_tipo' => 'banca',
                'entidad_id' => $arbol['banca']->id,
                'moneda' => 'bs',
                'limite_maximo' => 500,
            ]);

        $response->assertStatus(422);
        $content = (string) ($response->json('message') ?? $response->getContent());
        $this->assertStringContainsString('100', $content);

        $this->assertDatabaseMissing('juego_limites', [
            'juego_id' => $juego->id,
            'entidad_tipo' => 'banca',
            'entidad_id' => $arbol['banca']->id,
            'moneda' => 'bs',
        ]);

        $this->actingAs($super, 'sanctum')
            ->putJson('/api/v1/limites/'.$juego->id, [
                'entidad_tipo' => 'banca',
                'entidad_id' => $arbol['banca']->id,
                'moneda' => 'bs',
                'limite_maximo' => 90,
            ])
            ->assertSuccessful();

        $this->assertDatabaseHas('juego_limites', [
            'juego_id' => $juego->id,
            'entidad_tipo' => 'banca',
            'entidad_id' => $arbol['banca']->id,
            'moneda' => 'bs',
            'limite_maximo' => 90,
        ]);
    }

    public function test_restrictividad_minimo_usa_el_ancestro_mas_cercano_con_valor_no_nulo(): void
    {
        $arbol = $this->arbol();
        $juego = $this->juego();
        $this->limpiarLimites($juego);
        $super = $this->superUser();

        // Caso simétrico: el ancestro más cercano (master) tiene max pero su
        // min es null; el piso efectivo sigue siendo el min 10 del super.
        $this->crearLimite($juego, 'super_master', (int) $arbol['super']->id, [
            'limite_minimo' => 10,
        ]);
        $this->crearLimite($juego, 'master', (int) $arbol['master']->id, [
            'limite_minimo' => null,
            'limite_maximo' => 100,
        ]);

        $response = $this->actingAs($super, 'sanctum')
            ->putJson('/api/v1/limites/'.$juego->id, [
                'entidad_tipo' => 'banca',
                'entidad_id' => $arbol['banca']->id,
                'moneda' => 'bs',
                'limite_minimo' => 5,
            ]);

        $response->assertStatus(422);
        $content = (string) ($response->json('message') ?? $response->getContent());
        $this->assertStringContainsString('10', $content);

        $this->assertDatabaseMissing('juego_limites', [
            'juego_id' => $juego->id,
            'entidad_tipo' => 'banca',
            'entidad_id' => $arbol['banca']->id,
            'moneda' => 'bs',
        ]);

        $this->actingAs($super, 'sanctum')
            ->putJson('/api/v1/limites/'.$juego->id, [
                'entidad_tipo' => 'banca',
                'entidad_id' => $arbol['banca']->id,
                'moneda' => 'bs',
                'limite_minimo' => 20,
            ])
            ->assertSuccessful();

        $this->assertDatabaseHas('juego_limites', [
            'juego_id' => $juego->id,
            'entidad_tipo' => 'banca',
            'entidad_id' => $arbol['banca']->id,
            'moneda' => 'bs',
            'limite_minimo' => 20,
        ]);
    }

    public function test_restrictividad_tiempo_usa_el_ancestro_mas_cercano_con_valor_no_nulo(): void
    {
        $arbol = $this->arbol();
        $juego = $this->juego();
        $this->limpiarLimites($juego);
        $super = $this->superUser();

        $this->crearLimite($juego, 'super_master', (int) $arbol['super']->id, [
            'limite_tiempo' => 30,
        ]);
        $this->crearLimite($juego, 'master', (int) $arbol['master']->id, [
            'limite_minimo' => 10,
            'limite_tiempo' => null,
        ]);

        $response = $this->actingAs($super, 'sanctum')
            ->putJson('/api/v1/limites/'.$juego->id, [
                'entidad_tipo' => 'banca',
                'entidad_id' => $arbol['banca']->id,
                'moneda' => 'bs',
                'limite_tiempo' => 45,
            ]);

        $response->assertStatus(422);
        $content = (string) ($response->json('message') ?? $response->getContent());
        $this->assertStringContainsString('30', $content);

        $this->assertDatabaseMissing('juego_limites', [
            'juego_id' => $juego->id,
            'entidad_tipo' => 'banca',
            'entidad_id' => $arbol['banca']->id,
            'moneda' => 'bs',
        ]);

        $this->actingAs($super, 'sanctum')
            ->putJson('/api/v1/limites/'.$juego->id, [
                'entidad_tipo' => 'banca',
                'entidad_id' => $arbol['banca']->id,
                'moneda' => 'bs',
                'limite_tiempo' => 20,
            ])
            ->assertSuccessful();

        $this->assertDatabaseHas('juego_limites', [
            'juego_id' => $juego->id,
            'entidad_tipo' => 'banca',
            'entidad_id' => $arbol['banca']->id,
            'moneda' => 'bs',
            'limite_tiempo' => 20,
        ]);
    }
}
