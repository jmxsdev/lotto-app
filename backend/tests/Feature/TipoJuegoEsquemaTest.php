<?php

namespace Tests\Feature;

use App\Models\Banca;
use App\Models\Grupo;
use App\Models\Juego;
use App\Models\JuegoLimite;
use App\Models\TipoJuego;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * F3b-05c — el `limites_schema` del tipo de juego manda en la validación
 * backend sobre las columnas soportadas por `juego_limites`.
 */
final class TipoJuegoEsquemaTest extends TestCase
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

    private function juegoConEsquema(array $schema): Juego
    {
        $tipo = TipoJuego::create([
            'codigo' => 'test-schema-'.uniqid(),
            'nombre' => 'Tipo Test',
            'activo' => true,
            'limites_schema' => $schema,
        ]);

        return Juego::create([
            'name' => 'Juego Schema '.uniqid(),
            'slug' => 'juego-schema-'.uniqid(),
            'type' => 'animalitos',
            'tipo_id' => $tipo->id,
            'active' => true,
        ]);
    }

    public function test_schema_sin_tiempo_rechaza_limite_tiempo(): void
    {
        $juego = $this->juegoConEsquema([
            ['key' => 'limite_minimo', 'label' => 'Mínimo', 'type' => 'decimal'],
            ['key' => 'limite_maximo', 'label' => 'Máximo', 'type' => 'decimal'],
        ]);
        $banca = Banca::where('code', 'BT001')->firstOrFail();

        $this->actingAs($this->superUser(), 'sanctum')
            ->putJson('/api/v1/limites/'.$juego->id, [
                'entidad_tipo' => 'banca',
                'entidad_id' => $banca->id,
                'moneda' => 'bs',
                'limite_tiempo' => 10,
            ])
            ->assertStatus(422);
    }

    public function test_schema_permite_columnas_declaradas(): void
    {
        $juego = $this->juegoConEsquema([
            ['key' => 'limite_minimo', 'label' => 'Mínimo', 'type' => 'decimal'],
            ['key' => 'limite_maximo', 'label' => 'Máximo', 'type' => 'decimal'],
        ]);
        $banca = Banca::where('code', 'BT001')->firstOrFail();

        $this->actingAs($this->superUser(), 'sanctum')
            ->putJson('/api/v1/limites/'.$juego->id, [
                'entidad_tipo' => 'banca',
                'entidad_id' => $banca->id,
                'moneda' => 'bs',
                'limite_maximo' => 100,
            ])
            ->assertSuccessful();

        $this->assertSame(100.0, (float) JuegoLimite::where([
            'juego_id' => $juego->id,
            'entidad_tipo' => 'banca',
            'entidad_id' => $banca->id,
            'moneda' => 'bs',
        ])->value('limite_maximo'));
    }

    public function test_juego_id_del_cuerpo_no_puede_desviar_la_restrictividad(): void
    {
        $juego = $this->juegoConEsquema([
            ['key' => 'limite_minimo', 'label' => 'Mínimo', 'type' => 'decimal'],
            ['key' => 'limite_maximo', 'label' => 'Máximo', 'type' => 'decimal'],
        ]);
        $otro = $this->juegoConEsquema([
            ['key' => 'limite_minimo', 'label' => 'Mínimo', 'type' => 'decimal'],
            ['key' => 'limite_maximo', 'label' => 'Máximo', 'type' => 'decimal'],
        ]);

        $banca = Banca::where('code', 'BT001')->firstOrFail();
        $grupo = Grupo::where('code', 'GT001')->firstOrFail();

        JuegoLimite::create([
            'juego_id' => $juego->id,
            'entidad_tipo' => 'banca',
            'entidad_id' => $banca->id,
            'moneda' => 'bs',
            'limite_maximo' => 100,
        ]);

        JuegoLimite::create([
            'juego_id' => $otro->id,
            'entidad_tipo' => 'banca',
            'entidad_id' => $banca->id,
            'moneda' => 'bs',
            'limite_maximo' => 1000,
        ]);

        // El cuerpo apunta a `$otro` (más permisivo) mientras la ruta es `$juego`.
        $this->actingAs($this->superUser(), 'sanctum')
            ->putJson('/api/v1/limites/'.$juego->id, [
                'entidad_tipo' => 'grupo',
                'entidad_id' => $grupo->id,
                'moneda' => 'bs',
                'juego_id' => $otro->id,
                'limite_maximo' => 500,
            ])
            ->assertStatus(422);

        $this->assertDatabaseMissing('juego_limites', [
            'juego_id' => $juego->id,
            'entidad_tipo' => 'grupo',
            'entidad_id' => $grupo->id,
            'moneda' => 'bs',
        ]);
    }

    public function test_schema_rechaza_campo_no_soportado(): void
    {
        $juego = $this->juegoConEsquema([
            ['key' => 'limite_maximo', 'label' => 'Máximo', 'type' => 'decimal'],
        ]);
        $banca = Banca::where('code', 'BT001')->firstOrFail();

        $this->actingAs($this->superUser(), 'sanctum')
            ->putJson('/api/v1/limites/'.$juego->id, [
                'entidad_tipo' => 'banca',
                'entidad_id' => $banca->id,
                'moneda' => 'bs',
                'campo_nuevo' => 1,
            ])
            ->assertStatus(422);
    }
}
