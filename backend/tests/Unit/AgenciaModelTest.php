<?php

namespace Tests\Unit;

use App\Models\Agencia;
use App\Models\Banca;
use App\Models\Grupo;
use App\Models\Taquilla;
use App\Models\User;
use App\Support\Scope\AlcanceService;
use App\Support\Scope\UsuariosPorOperador;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AgenciaModelTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    private function crearAgenciaConDescendientes(): array
    {
        $banca = Banca::factory()->create(['name' => 'Banca Model', 'code' => 'BM001']);
        $grupo = Grupo::factory()->create(['name' => 'Grupo Model', 'code' => 'GM001', 'banca_id' => $banca->id]);
        $agencia = Agencia::factory()->create(['name' => 'Local Model', 'code' => 'LM001', 'grupo_id' => $grupo->id]);
        $taquilla = Taquilla::factory()->create(['grupo_id' => $grupo->id, 'agencia_id' => $agencia->id, 'code' => 'TM001']);
        $user = User::factory()->withRole('taquilla')->create([
            'taquilla_id' => $taquilla->id,
            'agencia_id' => $agencia->id,
        ]);

        return [$banca, $grupo, $agencia, $taquilla, $user];
    }

    public function test_agencia_pertenece_a_grupo_y_tiene_taquillas_y_usuarios()
    {
        [, $grupo, $agencia, $taquilla, $user] = $this->crearAgenciaConDescendientes();

        $this->assertEquals($grupo->id, $agencia->grupo->id);
        $this->assertTrue($agencia->taquillas->contains($taquilla));
        $this->assertTrue(
            UsuariosPorOperador::deEntidad('agencia', [$agencia->id])->get()->contains($user)
        );
        $this->assertEquals($agencia->id, $taquilla->agencia->id);
        $this->assertEquals($agencia->id, $user->ambito()->agenciaId());
        $this->assertTrue($grupo->agencias->contains($agencia));
    }

    public function test_borrar_agencia_con_taquillas_es_rechazado_por_la_fk()
    {
        // Toda taquilla tiene local: borrar físicamente una agencia que aún
        // tiene taquillas lo rechaza la FK (restrictOnDelete). El camino
        // legítimo es el destroy de la API, que primero pasa las taquillas
        // a soft-delete conservando su agencia_id.
        [, , $agencia, $taquilla] = $this->crearAgenciaConDescendientes();

        try {
            // Transacción anidada (savepoint): el rechazo de la FK no
            // deja la transacción de RefreshDatabase en estado abortado.
            DB::transaction(fn () => $agencia->forceDelete());
            $this->fail('La base permitió borrar una agencia con taquillas.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }

        $this->assertDatabaseHas('agencias', ['id' => $agencia->id]);
        $this->assertSame($agencia->id, $taquilla->fresh()->agencia_id);
    }

    public function test_master_banca_ids_devuelve_solo_bancas_del_master()
    {
        $master = User::factory()->withRole('master')->create();
        $super = User::where('email', 'super@lotto.com')->first();

        $masterEntity = $this->masterEntityFor($master);

        $banca1 = Banca::factory()->create(['name' => 'Banca Master 1', 'code' => 'BM101', 'master_id' => $masterEntity->id]);
        $banca2 = Banca::factory()->create(['name' => 'Banca Master 2', 'code' => 'BM102', 'master_id' => $masterEntity->id]);
        Banca::factory()->create(['name' => 'Banca Ajena', 'code' => 'BM103']);

        $ids = app(AlcanceService::class)->bancasDeMaster($master);
        $this->assertCount(2, $ids);
        $this->assertTrue($ids->contains($banca1->id));
        $this->assertTrue($ids->contains($banca2->id));
        $this->assertFalse($ids->contains(Banca::where('code', 'BM103')->first()->id));

        // El super (sin bancas como master) obtiene lista vacía
        $this->assertCount(0, app(AlcanceService::class)->bancasDeMaster($super));
    }

    public function test_banca_master_relacion_devuelve_entidad_master()
    {
        $master = User::where('email', 'master@lotto.com')->first();
        $masterEntity = $this->masterEntityFor($master);
        $banca = Banca::factory()->create(['name' => 'Banca Rel', 'code' => 'BREL', 'master_id' => $masterEntity->id]);

        $this->assertEquals($masterEntity->id, $banca->master->id);
        $this->assertEquals($master->id, $banca->master->operador->user_id);
    }
}
