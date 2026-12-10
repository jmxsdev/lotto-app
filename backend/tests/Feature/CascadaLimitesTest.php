<?php

namespace Tests\Feature;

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
 * F3b-08a — cascada B de límites por juego.
 *
 * Cuando un padre baja su máximo o sube su mínimo, los overrides de sus
 * descendientes se ajustan para no quedar fuera del nuevo techo/piso. Las
 * celdas sin override heredan solas y no se tocan.
 */
final class CascadaLimitesTest extends TestCase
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

    private function crearLimite(int $juegoId, Banca $banca, ?Grupo $grupo, ?Taquilla $taquilla, array $valores): JuegoLimite
    {
        return JuegoLimite::updateOrCreate([
            'juego_id' => $juegoId,
            'banca_id' => $banca->id,
            'grupo_id' => $grupo?->id,
            'taquilla_id' => $taquilla?->id,
            'moneda' => 'bs',
        ], $valores);
    }

    public function test_bajar_el_maximo_del_padre_ajusta_los_overrides_de_los_hijos(): void
    {
        $juego = $this->juego();
        $banca = Banca::where('code', 'BT001')->firstOrFail();
        $grupo = Grupo::where('code', 'GT001')->firstOrFail();
        $taquilla = Taquilla::where('code', 'TT001')->firstOrFail();

        $this->crearLimite($juego->id, $banca, null, null, ['limite_maximo' => 500]);
        $this->crearLimite($juego->id, $banca, $grupo, null, ['limite_maximo' => 400]);
        $this->crearLimite($juego->id, $banca, $grupo, $taquilla, ['limite_maximo' => 300]);

        $this->actingAs($this->superUser(), 'sanctum')
            ->putJson('/api/v1/limites/'.$juego->id, [
                'banca_id' => $banca->id,
                'moneda' => 'bs',
                'limite_maximo' => 200,
            ])
            ->assertOk();

        $this->assertSame(200.0, (float) JuegoLimite::where([
            'juego_id' => $juego->id,
            'banca_id' => $banca->id,
            'grupo_id' => null,
            'taquilla_id' => null,
        ])->value('limite_maximo'));

        $this->assertSame(200.0, (float) JuegoLimite::where([
            'juego_id' => $juego->id,
            'banca_id' => $banca->id,
            'grupo_id' => $grupo->id,
            'taquilla_id' => null,
        ])->value('limite_maximo'));

        $this->assertSame(200.0, (float) JuegoLimite::where([
            'juego_id' => $juego->id,
            'banca_id' => $banca->id,
            'grupo_id' => $grupo->id,
            'taquilla_id' => $taquilla->id,
        ])->value('limite_maximo'));
    }

    public function test_bajar_el_tiempo_del_padre_ajusta_los_overrides_de_los_hijos(): void
    {
        $juego = $this->juego();
        $banca = Banca::where('code', 'BT001')->firstOrFail();
        $grupo = Grupo::where('code', 'GT001')->firstOrFail();
        $taquilla = Taquilla::where('code', 'TT001')->firstOrFail();

        $this->crearLimite($juego->id, $banca, null, null, ['limite_tiempo' => 60]);
        $this->crearLimite($juego->id, $banca, $grupo, null, ['limite_tiempo' => 50]);
        $this->crearLimite($juego->id, $banca, $grupo, $taquilla, ['limite_tiempo' => 40]);

        $this->actingAs($this->superUser(), 'sanctum')
            ->putJson('/api/v1/limites/'.$juego->id, [
                'banca_id' => $banca->id,
                'moneda' => 'bs',
                'limite_tiempo' => 30,
            ])
            ->assertOk();

        $this->assertSame(30, (int) JuegoLimite::where([
            'juego_id' => $juego->id,
            'banca_id' => $banca->id,
            'grupo_id' => $grupo->id,
            'taquilla_id' => null,
        ])->value('limite_tiempo'));

        $this->assertSame(30, (int) JuegoLimite::where([
            'juego_id' => $juego->id,
            'banca_id' => $banca->id,
            'grupo_id' => $grupo->id,
            'taquilla_id' => $taquilla->id,
        ])->value('limite_tiempo'));
    }

    public function test_hijo_no_puede_superar_el_tiempo_del_padre(): void
    {
        $juego = $this->juego();
        $banca = Banca::where('code', 'BT001')->firstOrFail();
        $grupo = Grupo::where('code', 'GT001')->firstOrFail();

        $this->crearLimite($juego->id, $banca, null, null, ['limite_tiempo' => 30]);

        $this->actingAs($this->superUser(), 'sanctum')
            ->putJson('/api/v1/limites/'.$juego->id, [
                'banca_id' => $banca->id,
                'grupo_id' => $grupo->id,
                'moneda' => 'bs',
                'limite_tiempo' => 45,
            ])
            ->assertStatus(422);
    }

    public function test_subir_el_minimo_del_padre_ajusta_los_overrides_de_los_hijos(): void
    {
        $juego = $this->juego();
        $banca = Banca::where('code', 'BT001')->firstOrFail();
        $grupo = Grupo::where('code', 'GT001')->firstOrFail();

        $this->crearLimite($juego->id, $banca, null, null, ['limite_minimo' => 10]);
        $this->crearLimite($juego->id, $banca, $grupo, null, ['limite_minimo' => 5]);

        $this->actingAs($this->superUser(), 'sanctum')
            ->putJson('/api/v1/limites/'.$juego->id, [
                'banca_id' => $banca->id,
                'moneda' => 'bs',
                'limite_minimo' => 20,
            ])
            ->assertOk();

        $this->assertSame(20.0, (float) JuegoLimite::where([
            'juego_id' => $juego->id,
            'banca_id' => $banca->id,
            'grupo_id' => $grupo->id,
            'taquilla_id' => null,
        ])->value('limite_minimo'));
    }
}
