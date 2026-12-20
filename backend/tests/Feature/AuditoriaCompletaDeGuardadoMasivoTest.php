<?php

namespace Tests\Feature;

use App\Models\AuditEvent;
use App\Models\Banca;
use App\Models\Juego;
use App\Models\JuegoLimite;
use App\Models\Master;
use App\Models\SuperMaster;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\EscenariosDeAlcanceGlobal;
use Tests\TestCase;

/**
 * Evidencia de auditoría completa del guardado masivo de límites.
 *
 * Un guardado masivo expande cada ítem a todas las entidades del alcance, así
 * que la fila de auditoría tiene que conservar el estado anterior de TODAS las
 * claves afectadas para que un rollback de datos sea posible: un snapshot por
 * clave que tenía fila y la lista de claves que no tenían fila (revertir esas
 * es borrar). Estas pruebas fijan que no quede ninguna clave fuera del
 * `before`, ni por tope de claves seguidas ni por muestra de ítems.
 */
final class AuditoriaCompletaDeGuardadoMasivoTest extends TestCase
{
    use EscenariosDeAlcanceGlobal;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    public function test_el_before_conserva_el_estado_anterior_de_cada_clave_con_fila(): void
    {
        $principal = $this->principalDeSistema();
        $juego = $this->juego('juego-auditoria-completa');
        $bancas = $this->bancas(25);

        foreach ($bancas as $indice => $banca) {
            $this->filaPrevia($juego, $banca, 100 + $indice);
        }

        $this->actingAs($principal, 'sanctum')
            ->postJson('/api/v1/limites/batch', [
                'scope' => ['tipo' => 'bancas'],
                'limites' => [
                    ['juego_id' => $juego->id, 'moneda' => 'bs', 'limite_maximo' => 500],
                ],
                'reason_code' => 'business_decision',
            ])
            ->assertCreated();

        $evento = $this->eventoDeLote();

        $this->assertSame(25, $evento->context['count'], 'cada banca del alcance es una clave afectada');
        $this->assertSame(25, $evento->context['tracked'], 'ninguna clave queda sin seguir');
        $this->assertFalse($evento->context['truncated'], 'la evidencia no puede quedar truncada');

        $this->assertSame(25, $evento->before['count']);
        $this->assertCount(25, $this->itemsDe($evento->before), 'el before guarda un snapshot por clave con fila');
        $this->assertSame([], $this->clavesSinFilaDe($evento->before));

        $antesPorEntidad = $this->porEntidad($this->itemsDe($evento->before));

        foreach ($bancas as $indice => $banca) {
            $this->assertEquals(100.0 + $indice, $antesPorEntidad[$banca->id]['limite_maximo']);
        }
    }

    public function test_las_claves_sin_fila_previa_quedan_registradas(): void
    {
        $principal = $this->principalDeSistema();
        $juego = $this->juego('juego-auditoria-sin-fila');
        $bancas = $this->bancas(4);

        $this->filaPrevia($juego, $bancas[0], 111);
        $this->filaPrevia($juego, $bancas[1], 222);

        $this->actingAs($principal, 'sanctum')
            ->postJson('/api/v1/limites/batch', [
                'scope' => ['tipo' => 'bancas'],
                'limites' => [
                    ['juego_id' => $juego->id, 'moneda' => 'bs', 'limite_maximo' => 500],
                ],
                'reason_code' => 'business_decision',
            ])
            ->assertCreated();

        $evento = $this->eventoDeLote();

        $this->assertSame(2, $evento->before['count']);
        $this->assertCount(2, $this->itemsDe($evento->before));

        $sinFila = array_map(
            static fn (array $clave): int => (int) $clave['entidad_id'],
            $this->clavesSinFilaDe($evento->before),
        );
        sort($sinFila);

        $this->assertSame([$bancas[2]->id, $bancas[3]->id], $sinFila, 'revertir estas claves es borrar la fila creada');
    }

    public function test_el_before_de_un_lote_posterior_permite_reconstruir_los_valores_previos(): void
    {
        $principal = $this->principalDeSistema();
        $juego = $this->juego('juego-auditoria-rollback');
        $bancas = $this->bancas(3);

        $this->actingAs($principal, 'sanctum')
            ->postJson('/api/v1/limites/batch', [
                'scope' => ['tipo' => 'bancas'],
                'limites' => [
                    ['juego_id' => $juego->id, 'moneda' => 'usd', 'limite_maximo' => 50],
                ],
                'reason_code' => 'business_decision',
            ])
            ->assertCreated();

        $this->actingAs($principal, 'sanctum')
            ->postJson('/api/v1/limites/batch', [
                'scope' => ['tipo' => 'bancas'],
                'limites' => [
                    ['juego_id' => $juego->id, 'moneda' => 'usd', 'limite_maximo' => 80],
                ],
                'reason_code' => 'business_decision',
            ])
            ->assertCreated();

        $evento = $this->eventoDeLote();
        $antesPorEntidad = $this->porEntidad($this->itemsDe($evento->before));
        $despuesPorEntidad = $this->porEntidad($this->itemsDe($evento->after));

        foreach ($bancas as $banca) {
            $this->assertEquals(50.0, $antesPorEntidad[$banca->id]['limite_maximo']);
            $this->assertEquals(80.0, $despuesPorEntidad[$banca->id]['limite_maximo']);
        }
    }

    public function test_un_lote_con_mas_claves_que_entidades_no_queda_truncado(): void
    {
        $principal = $this->principalDeSistema();
        $juego = $this->juego('juego-auditoria-alcance-grande');
        $bancas = $this->bancas(500);

        foreach (array_slice($bancas, 0, 30) as $indice => $banca) {
            $this->filaPrevia($juego, $banca, 10 + $indice);
        }

        $this->actingAs($principal, 'sanctum')
            ->postJson('/api/v1/limites/batch', [
                'scope' => ['tipo' => 'bancas'],
                'limites' => [
                    ['juego_id' => $juego->id, 'moneda' => 'bs', 'limite_maximo' => 5],
                    ['juego_id' => $juego->id, 'moneda' => 'usd', 'limite_maximo' => 5],
                ],
                'reason_code' => 'business_decision',
            ])
            ->assertCreated();

        $evento = $this->eventoDeLote();

        $this->assertSame(1000, $evento->context['count'], 'dos ítems sobre 500 entidades son 1000 claves');
        $this->assertSame(1000, $evento->context['tracked']);
        $this->assertFalse($evento->context['truncated']);
        $this->assertCount(30, $this->itemsDe($evento->before), 'cada clave con fila previa queda en la evidencia');
        $this->assertCount(970, $this->clavesSinFilaDe($evento->before), 'cada clave sin fila previa queda registrada');
        $this->assertCount(1000, $this->itemsDe($evento->after));
    }

    private function filaPrevia(Juego $juego, Banca $banca, float $limiteMaximo): void
    {
        JuegoLimite::create([
            'juego_id' => $juego->id,
            'entidad_tipo' => 'banca',
            'entidad_id' => $banca->id,
            'moneda' => 'bs',
            'limite_maximo' => $limiteMaximo,
        ]);
    }

    /**
     * Snapshots de todas las páginas de un resumen de evidencia.
     *
     * @param  array{paginas: array<int, array{items: array<int, array<string, mixed>>, claves_sin_fila: array<int, array<string, mixed>>}>}  $resumen
     * @return array<int, array<string, mixed>>
     */
    private function itemsDe(array $resumen): array
    {
        $items = [];

        foreach ($resumen['paginas'] as $pagina) {
            foreach ($pagina['items'] as $item) {
                $items[] = $item;
            }
        }

        return $items;
    }

    /**
     * Claves sin fila previa de todas las páginas de un resumen.
     *
     * @param  array{paginas: array<int, array{items: array<int, array<string, mixed>>, claves_sin_fila: array<int, array<string, mixed>>}>}  $resumen
     * @return array<int, array<string, mixed>>
     */
    private function clavesSinFilaDe(array $resumen): array
    {
        $claves = [];

        foreach ($resumen['paginas'] as $pagina) {
            foreach ($pagina['claves_sin_fila'] as $clave) {
                $claves[] = $clave;
            }
        }

        return $claves;
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     * @return array<int, array<string, mixed>>
     */
    private function porEntidad(array $items): array
    {
        $porEntidad = [];

        foreach ($items as $item) {
            $porEntidad[(int) $item['entidad_id']] = $item;
        }

        return $porEntidad;
    }

    /**
     * @return array<int, Banca>
     */
    private function bancas(int $cantidad): array
    {
        $super = SuperMaster::factory()->create(['name' => 'Super auditoría', 'code' => 'SM-AUDITORIA']);
        $master = Master::factory()->create([
            'super_master_id' => $super->id,
            'name' => 'Master auditoría',
            'code' => 'M-AUDITORIA',
        ]);

        $bancas = [];

        for ($indice = 0; $indice < $cantidad; $indice++) {
            $bancas[] = Banca::factory()->create([
                'master_id' => $master->id,
                'name' => 'Banca auditoría '.$indice,
                'code' => 'BC-AUD-'.$indice,
            ]);
        }

        return $bancas;
    }

    private function juego(string $slug): Juego
    {
        return Juego::create([
            'name' => 'Juego de auditoría masiva',
            'slug' => $slug,
            'type' => 'animalitos',
            'active' => true,
        ]);
    }

    private function eventoDeLote(): AuditEvent
    {
        return AuditEvent::query()->where('action', 'game.limits_batch_updated')->latest('id')->firstOrFail();
    }
}
