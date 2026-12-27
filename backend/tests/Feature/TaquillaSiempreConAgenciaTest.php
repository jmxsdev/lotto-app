<?php

namespace Tests\Feature;

use App\Models\Agencia;
use App\Models\Grupo;
use App\Models\Taquilla;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Invariante: toda taquilla tiene siempre un local (agencia) coherente con
 * su grupo. El caso "taquilla sin agencia" deja de existir: la factory y el
 * modelo lo garantizan, y la columna es NOT NULL en la base.
 */
class TaquillaSiempreConAgenciaTest extends TestCase
{
    use RefreshDatabase;

    public function test_la_factory_crea_la_taquilla_con_un_local_del_grupo(): void
    {
        $grupo = Grupo::factory()->create();

        $taquilla = Taquilla::factory()->create(['grupo_id' => $grupo->id]);

        $this->assertNotNull($taquilla->agencia_id);
        $this->assertSame($grupo->id, Agencia::findOrFail($taquilla->agencia_id)->grupo_id);
    }

    public function test_el_modelo_asigna_un_local_del_grupo_si_no_se_indica(): void
    {
        $grupo = Grupo::factory()->create();

        $taquilla = Taquilla::create([
            'name' => 'Taquilla directa',
            'code' => 'TDIR01',
            'grupo_id' => $grupo->id,
            'active' => true,
        ]);

        $this->assertNotNull($taquilla->agencia_id);
        $agenciaAsignada = Agencia::findOrFail($taquilla->agencia_id);
        $this->assertSame($grupo->id, $agenciaAsignada->grupo_id);
        $this->assertSame('Local asignado automáticamente', $agenciaAsignada->name);
    }

    public function test_la_base_rechaza_una_taquilla_sin_local(): void
    {
        $grupo = Grupo::factory()->create();

        try {
            DB::table('taquillas')->insert([
                'name' => 'Taquilla sin local',
                'code' => 'TSL001',
                'grupo_id' => $grupo->id,
                'active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $this->fail('La base aceptó una taquilla con agencia_id null.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }
    }
}
