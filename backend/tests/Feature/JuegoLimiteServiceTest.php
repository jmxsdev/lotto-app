<?php

namespace Tests\Feature;

use App\Models\Banca;
use App\Models\Juego;
use App\Models\JuegoLimite;
use App\Services\JuegoLimiteService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Cobertura directa de JuegoLimiteService (8 callers, sin tests propios).
 *
 * `fraccion` sigue dormido; `limite_tiempo` ya es un límite real:
 *  - un ítem con fraccion + campos vigentes persiste solo los vigentes;
 *  - un ítem solo con fraccion queda sin campos configurables → 422;
 *  - la semántica null→elimina-fila se conserva intacta.
 */
class JuegoLimiteServiceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    private function servicio(): JuegoLimiteService
    {
        return new JuegoLimiteService;
    }

    private function bancaSeeded(): Banca
    {
        return Banca::where('code', 'BT001')->first();
    }

    private function juegoNuevo(): Juego
    {
        return Juego::create([
            'name' => 'Juego Service Test',
            'slug' => 'juego-service-'.uniqid(),
            'type' => 'animalitos',
            'active' => true,
        ]);
    }

    private function claveBanca(Juego $juego, Banca $banca): array
    {
        return [
            'juego_id' => $juego->id,
            'entidad_tipo' => 'banca',
            'entidad_id' => $banca->id,
            'moneda' => 'bs',
        ];
    }

    public function test_aplicar_item_persiste_limite_tiempo_e_ignora_fraccion()
    {
        $banca = $this->bancaSeeded();
        $juego = $this->juegoNuevo();
        $resultados = [];

        $this->servicio()->aplicarItemLimite([
            'juego_id' => $juego->id,
            'entidad_tipo' => 'banca',
            'entidad_id' => $banca->id,
            'moneda' => 'bs',
            'limite_minimo' => 100,
            'fraccion' => true,
            'limite_tiempo' => 30,
        ], null, $resultados);

        $this->assertCount(1, $resultados);

        $limite = JuegoLimite::where($this->claveBanca($juego, $banca))->first();

        $this->assertNotNull($limite);
        $this->assertSame(100.0, (float) $limite->limite_minimo);
        $this->assertFalse((bool) $limite->fraccion);
        $this->assertSame(30, (int) $limite->limite_tiempo);
    }

    public function test_campo_de_participacion_se_rechaza_como_limite(): void
    {
        $juego = Juego::where('slug', 'lotto-activo')->firstOrFail();

        try {
            $this->servicio()->validarClavesEsquema([
                'juego_id' => $juego->id,
                'porcentaje_participacion' => 5,
            ]);
            $this->fail('El campo de participación debe rechazarse como límite.');
        } catch (ValidationException $e) {
            $this->assertSame(
                'El campo de límite porcentaje_participacion se configura en participaciones, no como límite de juego.',
                $e->errors()['porcentaje_participacion'][0],
            );
        }
    }

    public function test_aplicar_item_solo_con_fraccion_lanza_422()
    {
        $banca = $this->bancaSeeded();
        $juego = $this->juegoNuevo();
        $resultados = [];

        try {
            $this->servicio()->aplicarItemLimite([
                'juego_id' => $juego->id,
                'entidad_tipo' => 'banca',
                'entidad_id' => $banca->id,
                'moneda' => 'bs',
                'fraccion' => true,
            ], null, $resultados);
            $this->fail('Un ítem solo con fraccion debe rechazarse con 422.');
        } catch (ValidationException $e) {
            $this->assertSame(
                'Cada ítem de límite debe incluir al menos un campo configurable.',
                $e->errors()['limites'][0],
            );
        }

        $this->assertDatabaseMissing('juego_limites', [
            'juego_id' => $juego->id, 'entidad_tipo' => 'banca', 'entidad_id' => $banca->id, 'moneda' => 'bs',
        ]);
    }

    public function test_aplicar_item_sin_campos_lanza_422()
    {
        $banca = $this->bancaSeeded();
        $juego = $this->juegoNuevo();
        $resultados = [];

        try {
            $this->servicio()->aplicarItemLimite([
                'juego_id' => $juego->id,
                'entidad_tipo' => 'banca',
                'entidad_id' => $banca->id,
                'moneda' => 'bs',
            ], null, $resultados);
            $this->fail('Un ítem sin campos configurables debe rechazarse con 422.');
        } catch (ValidationException $e) {
            $this->assertSame(
                'Cada ítem de límite debe incluir al menos un campo configurable.',
                $e->errors()['limites'][0],
            );
        }
    }

    public function test_aplicar_item_null_elimina_la_fila()
    {
        $banca = $this->bancaSeeded();
        $juego = $this->juegoNuevo();

        // Fila previa (juego sin filas sembradas)
        JuegoLimite::create(array_merge($this->claveBanca($juego, $banca), ['limite_minimo' => 100]));
        $this->assertDatabaseHas('juego_limites', $this->claveBanca($juego, $banca));

        $resultados = [];
        $this->servicio()->aplicarItemLimite([
            'juego_id' => $juego->id,
            'entidad_tipo' => 'banca',
            'entidad_id' => $banca->id,
            'moneda' => 'bs',
            'limite_minimo' => null,
        ], null, $resultados);

        // Semántica present-fields-only intacta: null explícito → elimina la fila
        $this->assertDatabaseMissing('juego_limites', $this->claveBanca($juego, $banca));
    }
}
