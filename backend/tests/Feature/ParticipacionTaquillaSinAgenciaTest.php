<?php

namespace Tests\Feature;

use App\Models\Grupo;
use App\Models\Taquilla;
use App\Services\ConfiguracionEntidadService;
use App\Services\ParticipacionService;
use Database\Seeders\DatabaseSeeder;
use DateTimeImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Lotto\Kernel\Participaciones\Domain\EntidadRef;
use Tests\TestCase;

/**
 * F3b-10a/10b — taquilla legacy sin `agencia_id`.
 *
 * La cadena no debe romperse: el padre directo pasa a ser su grupo y la
 * configuración/participación siguen heredando.
 */
final class ParticipacionTaquillaSinAgenciaTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    public function test_taquilla_sin_agencia_hereda_del_grupo(): void
    {
        $taquilla = Taquilla::where('code', 'TT001')->firstOrFail();
        $grupo = Grupo::where('code', 'GT001')->firstOrFail();

        $this->assertNull($taquilla->agencia_id);

        $padre = app(ParticipacionService::class)
            ->padreDe(new EntidadRef('taquilla', (int) $taquilla->id));

        $this->assertNotNull($padre);
        $this->assertSame('grupo', $padre->tipo);
        $this->assertSame((int) $grupo->id, $padre->id);

        $this->definirConfiguracion($grupo, ['vigencia_premios' => 15]);

        $config = app(ConfiguracionEntidadService::class)->obtener('taquilla', $taquilla);

        $this->assertSame(15, $config['efectiva']['vigencia_premios']['valor']);
        $this->assertSame('heredado', $config['efectiva']['vigencia_premios']['origen']);

        $estado = app(ParticipacionService::class)->estado(
            new EntidadRef('grupo', (int) $grupo->id),
            null,
            new DateTimeImmutable('now'),
        );

        $this->assertTrue(collect($estado['hijos'])->contains(
            fn (array $hijo): bool => $hijo['entidad']['tipo'] === 'taquilla'
                && (int) $hijo['entidad']['id'] === (int) $taquilla->id,
        ));
    }
}
