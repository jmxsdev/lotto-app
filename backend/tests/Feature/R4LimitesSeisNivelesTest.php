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
use App\Services\JuegoLimiteService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * R4 — límites genéricos y cascada B en los seis niveles.
 */
final class R4LimitesSeisNivelesTest extends TestCase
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

    private function aplicar(Juego $juego, string $tipo, int $entidadId, array $valores): JuegoLimite
    {
        $resultados = [];

        app(JuegoLimiteService::class)->aplicarItemLimite([
            'juego_id' => $juego->id,
            'entidad_tipo' => $tipo,
            'entidad_id' => $entidadId,
            'moneda' => 'bs',
        ] + $valores, null, $resultados);

        return $resultados[count($resultados) - 1];
    }

    private function limite(string $tipo, int $entidadId, Juego $juego): ?JuegoLimite
    {
        return JuegoLimite::query()
            ->where('juego_id', $juego->id)
            ->where('entidad_tipo', $tipo)
            ->where('entidad_id', $entidadId)
            ->where('moneda', 'bs')
            ->first();
    }

    public function test_crud_generico_persiste_y_lee_los_seis_niveles(): void
    {
        $arbol = $this->arbol();
        $juego = $this->juego();

        JuegoLimite::where('juego_id', $juego->id)->delete();

        $niveles = [
            ['super_master', (int) $arbol['super']->id],
            ['master', (int) $arbol['master']->id],
            ['banca', (int) $arbol['banca']->id],
            ['grupo', (int) $arbol['grupo']->id],
            ['agencia', (int) $arbol['agencia']->id],
            ['taquilla', (int) $arbol['taquilla']->id],
        ];

        foreach ($niveles as [$tipo, $id]) {
            $this->aplicar($juego, $tipo, $id, ['limite_minimo' => 0, 'limite_maximo' => 1_000]);
            $this->assertNotNull($this->limite($tipo, $id, $juego), "Debe existir el límite de {$tipo}.");
        }
    }

    public function test_cascada_b_ajusta_los_overrides_de_los_seis_niveles(): void
    {
        $arbol = $this->arbol();
        $juego = $this->juego();

        JuegoLimite::where('juego_id', $juego->id)->delete();

        $this->aplicar($juego, 'super_master', (int) $arbol['super']->id, ['limite_maximo' => 1_000]);
        $this->aplicar($juego, 'master', (int) $arbol['master']->id, ['limite_maximo' => 900]);
        $this->aplicar($juego, 'banca', (int) $arbol['banca']->id, ['limite_maximo' => 800]);
        $this->aplicar($juego, 'grupo', (int) $arbol['grupo']->id, ['limite_maximo' => 700]);
        $this->aplicar($juego, 'agencia', (int) $arbol['agencia']->id, ['limite_maximo' => 600]);
        $this->aplicar($juego, 'taquilla', (int) $arbol['taquilla']->id, ['limite_maximo' => 500]);

        // Bajar el techo de la raíz debe arrastrar a todos los descendientes.
        $this->aplicar($juego, 'super_master', (int) $arbol['super']->id, ['limite_maximo' => 100]);

        foreach ([
            ['super_master', (int) $arbol['super']->id],
            ['master', (int) $arbol['master']->id],
            ['banca', (int) $arbol['banca']->id],
            ['grupo', (int) $arbol['grupo']->id],
            ['agencia', (int) $arbol['agencia']->id],
            ['taquilla', (int) $arbol['taquilla']->id],
        ] as [$tipo, $id]) {
            $this->assertSame(100.0, (float) $this->limite($tipo, $id, $juego)?->limite_maximo, "Cascada B en {$tipo}.");
        }
    }

    public function test_api_acepta_entidad_generica_para_niveles_nuevos(): void
    {
        $arbol = $this->arbol();
        $juego = $this->juego();
        $super = $this->superUser();

        JuegoLimite::where('juego_id', $juego->id)->delete();

        $this->actingAs($super, 'sanctum')
            ->putJson('/api/v1/limites/'.$juego->id, [
                'entidad_tipo' => 'super_master',
                'entidad_id' => $arbol['super']->id,
                'moneda' => 'bs',
                'limite_maximo' => 1_000,
            ])
            ->assertSuccessful();

        $this->actingAs($super, 'sanctum')
            ->putJson('/api/v1/limites/'.$juego->id, [
                'entidad_tipo' => 'master',
                'entidad_id' => $arbol['master']->id,
                'moneda' => 'bs',
                'limite_maximo' => 900,
            ])
            ->assertSuccessful();

        $this->actingAs($super, 'sanctum')
            ->putJson('/api/v1/limites/'.$juego->id, [
                'entidad_tipo' => 'agencia',
                'entidad_id' => $arbol['agencia']->id,
                'moneda' => 'bs',
                'limite_maximo' => 100,
            ])
            ->assertSuccessful();

        $this->assertNotNull($this->limite('super_master', (int) $arbol['super']->id, $juego));
        $this->assertNotNull($this->limite('master', (int) $arbol['master']->id, $juego));
        $this->assertNotNull($this->limite('agencia', (int) $arbol['agencia']->id, $juego));
    }
}
