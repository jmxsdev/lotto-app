<?php

namespace Tests\Feature;

use App\Models\Agencia;
use App\Models\Banca;
use App\Models\Grupo;
use App\Models\Master;
use App\Models\SuperMaster;
use App\Models\Taquilla;
use App\Services\ArbolEntidadesService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Lotto\Kernel\Identidad\Domain\Nivel;
use Lotto\Kernel\Jerarquia\Domain\EntidadRef;
use Tests\TestCase;

/**
 * El servicio de árbol es el dueño único de la navegación: padre directo
 * por nivel (taquilla → agencia, sin salto a grupo), hijos, ancestros,
 * descendientes y cadenas raíz → entidad.
 */
final class ArbolEntidadesServiceTest extends TestCase
{
    use RefreshDatabase;

    private ArbolEntidadesService $arbol;

    private SuperMaster $superMaster;

    private Master $master;

    private Banca $banca;

    private Grupo $grupo;

    private Agencia $agencia;

    private Taquilla $taquilla;

    protected function setUp(): void
    {
        parent::setUp();

        $this->arbol = app(ArbolEntidadesService::class);
        $this->superMaster = SuperMaster::factory()->create();
        $this->master = Master::factory()->create(['super_master_id' => $this->superMaster->id]);
        $this->banca = Banca::factory()->create(['master_id' => $this->master->id]);
        $this->grupo = Grupo::factory()->create(['banca_id' => $this->banca->id]);
        $this->agencia = Agencia::factory()->create(['grupo_id' => $this->grupo->id]);
        $this->taquilla = Taquilla::factory()->forAgencia($this->agencia)->create();
    }

    private function refDe(string $tipo, int $id): EntidadRef
    {
        return new EntidadRef($tipo, $id);
    }

    public function test_padre_de_cada_nivel_es_su_padre_directo(): void
    {
        $this->assertSame(
            $this->refDe('agencia', $this->agencia->id)->clave(),
            $this->arbol->padreDe($this->refDe('taquilla', $this->taquilla->id))?->clave(),
        );
        $this->assertSame(
            $this->refDe('grupo', $this->grupo->id)->clave(),
            $this->arbol->padreDe($this->refDe('agencia', $this->agencia->id))?->clave(),
        );
        $this->assertSame(
            $this->refDe('banca', $this->banca->id)->clave(),
            $this->arbol->padreDe($this->refDe('grupo', $this->grupo->id))?->clave(),
        );
        $this->assertSame(
            $this->refDe('master', $this->master->id)->clave(),
            $this->arbol->padreDe($this->refDe('banca', $this->banca->id))?->clave(),
        );
        $this->assertSame(
            $this->refDe('super_master', $this->superMaster->id)->clave(),
            $this->arbol->padreDe($this->refDe('master', $this->master->id))?->clave(),
        );
        $this->assertNull($this->arbol->padreDe($this->refDe('super_master', $this->superMaster->id)));
    }

    public function test_hijos_directos_por_nivel(): void
    {
        $claves = static fn (array $pares): array => array_map(
            static fn (array $par): string => $par[0]->clave(),
            $pares,
        );

        $this->assertSame(
            [$this->refDe('agencia', $this->agencia->id)->clave()],
            $claves($this->arbol->hijosDe($this->refDe('grupo', $this->grupo->id))),
        );
        $this->assertSame(
            [$this->refDe('taquilla', $this->taquilla->id)->clave()],
            $claves($this->arbol->hijosDe($this->refDe('agencia', $this->agencia->id))),
        );
        $this->assertSame([], $this->arbol->hijosDe($this->refDe('taquilla', $this->taquilla->id)));
    }

    public function test_ancestros_y_descendientes_recorren_el_arbol(): void
    {
        $claves = static fn (array $refs): array => array_map(
            static fn (EntidadRef $ref): string => $ref->clave(),
            $refs,
        );

        $this->assertSame(
            [
                $this->refDe('agencia', $this->agencia->id)->clave(),
                $this->refDe('grupo', $this->grupo->id)->clave(),
                $this->refDe('banca', $this->banca->id)->clave(),
                $this->refDe('master', $this->master->id)->clave(),
                $this->refDe('super_master', $this->superMaster->id)->clave(),
            ],
            $claves($this->arbol->ancestros($this->refDe('taquilla', $this->taquilla->id))),
        );

        $this->assertSame(
            [
                $this->refDe('master', $this->master->id)->clave(),
                $this->refDe('banca', $this->banca->id)->clave(),
                $this->refDe('grupo', $this->grupo->id)->clave(),
                $this->refDe('agencia', $this->agencia->id)->clave(),
                $this->refDe('taquilla', $this->taquilla->id)->clave(),
            ],
            $claves($this->arbol->descendientes($this->refDe('super_master', $this->superMaster->id))),
        );
    }

    public function test_cadenas_de_refs_y_de_modelos_van_de_la_raiz_a_la_entidad(): void
    {
        $refs = $this->arbol->cadenaDeRefs($this->refDe('taquilla', $this->taquilla->id));
        $this->assertSame('super_master', $refs[0]->tipo);
        $this->assertSame('taquilla', $refs[array_key_last($refs)]->tipo);
        $this->assertCount(6, $refs);

        $modelos = $this->arbol->cadenaDeModelos($this->taquilla);
        $this->assertInstanceOf(SuperMaster::class, $modelos[0]);
        $this->assertSame($this->taquilla->id, $modelos[array_key_last($modelos)]->getKey());
        $this->assertCount(6, $modelos);
    }

    public function test_tipo_nivel_y_entidad_se_resuelven_desde_el_modelo_o_la_ref(): void
    {
        $this->assertSame('taquilla', $this->arbol->tipoDe($this->taquilla));
        $this->assertSame(Nivel::Taquilla, $this->arbol->nivelDe($this->taquilla));
        $this->assertSame(Nivel::Agencia, $this->arbol->nivelDe($this->refDe('agencia', $this->agencia->id)));
        $this->assertNull($this->arbol->nivelDe($this->refDe('local', 1)));

        $this->assertSame(
            $this->agencia->id,
            $this->arbol->entidad($this->refDe('agencia', $this->agencia->id))?->getKey(),
        );
        $this->assertNull($this->arbol->entidad($this->refDe('agencia', 999999)));
        $this->assertNull($this->arbol->entidad($this->refDe('local', 1)));
        $this->assertNull($this->arbol->padreDe($this->refDe('taquilla', 999999)));
    }
}
