<?php

namespace Tests\Feature;

use App\Models\Agencia;
use App\Models\ClaveOperativa;
use App\Models\Taquilla;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

final class MigrateTaquillaClavesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    public function test_mueve_la_clave_de_taquilla_al_ancestro_mas_cercano_sin_clave(): void
    {
        $taquilla = Taquilla::where('code', 'DEMO01')->firstOrFail();
        // DEMO01 siempre tiene local: el ancestro más cercano sin clave es
        // su agencia LT001.
        $agencia = $taquilla->agencia;

        $claveTaquilla = ClaveOperativa::create([
            'entidad_tipo' => 'taquilla',
            'entidad_id' => $taquilla->id,
            'tipo' => 'cierre_caja',
            'hash' => Hash::make('1234'),
            'activa' => true,
        ]);

        $migration = require database_path('migrations/2026_12_12_000001_move_taquilla_claves_to_ancestor.php');
        $migration->up();

        $this->assertFalse((bool) $claveTaquilla->fresh()->activa);

        $claveAgencia = ClaveOperativa::query()
            ->where('entidad_tipo', 'agencia')
            ->where('entidad_id', $agencia->id)
            ->where('tipo', 'cierre_caja')
            ->first();

        $this->assertNotNull($claveAgencia);
        $this->assertTrue((bool) $claveAgencia->activa);
        $this->assertSame($claveTaquilla->hash, $claveAgencia->hash);
    }

    public function test_si_el_ancestro_ya_tiene_clave_solo_desactiva_la_de_taquilla(): void
    {
        $taquilla = Taquilla::where('code', 'DEMO01')->firstOrFail();
        $grupo = $taquilla->grupo;

        // La agencia (ancestro inmediato) ya tiene clave activa, igual que
        // el grupo: no hay destino libre y solo se desactiva la de taquilla.
        ClaveOperativa::create([
            'entidad_tipo' => 'agencia',
            'entidad_id' => $taquilla->agencia_id,
            'tipo' => 'cierre_caja',
            'hash' => Hash::make('8888'),
            'activa' => true,
        ]);

        $claveGrupo = ClaveOperativa::create([
            'entidad_tipo' => 'grupo',
            'entidad_id' => $grupo->id,
            'tipo' => 'cierre_caja',
            'hash' => Hash::make('9999'),
            'activa' => true,
        ]);

        $claveTaquilla = ClaveOperativa::create([
            'entidad_tipo' => 'taquilla',
            'entidad_id' => $taquilla->id,
            'tipo' => 'cierre_caja',
            'hash' => Hash::make('1234'),
            'activa' => true,
        ]);

        $migration = require database_path('migrations/2026_12_12_000001_move_taquilla_claves_to_ancestor.php');
        $migration->up();

        $this->assertFalse((bool) $claveTaquilla->fresh()->activa);
        $this->assertSame(
            $claveGrupo->hash,
            $claveGrupo->fresh()->hash,
            'La clave existente del ancestro no se sobrescribe.',
        );
        $this->assertSame(
            1,
            ClaveOperativa::query()
                ->where('entidad_tipo', 'grupo')
                ->where('entidad_id', $grupo->id)
                ->where('tipo', 'cierre_caja')
                ->where('activa', true)
                ->count(),
        );
    }

    public function test_reactiva_una_fila_inactiva_en_el_ancestro_destino(): void
    {
        $grupo = Taquilla::where('code', 'DEMO01')->firstOrFail()->grupo;
        $agencia = Agencia::where('code', 'LT001')->firstOrFail();
        $banca = $grupo->banca;

        $taquilla = Taquilla::create([
            'name' => 'Taquilla Destino Inactivo',
            'code' => 'TTINAC01',
            'grupo_id' => $grupo->id,
            'agencia_id' => $agencia->id,
            'active' => true,
        ]);

        // Agencia y grupo tienen clave activa: el destino es la banca.
        ClaveOperativa::create([
            'entidad_tipo' => 'agencia',
            'entidad_id' => $agencia->id,
            'tipo' => 'cierre_caja',
            'hash' => Hash::make('1111'),
            'activa' => true,
        ]);
        ClaveOperativa::create([
            'entidad_tipo' => 'grupo',
            'entidad_id' => $grupo->id,
            'tipo' => 'cierre_caja',
            'hash' => Hash::make('2222'),
            'activa' => true,
        ]);

        $claveBancaInactiva = ClaveOperativa::create([
            'entidad_tipo' => 'banca',
            'entidad_id' => $banca->id,
            'tipo' => 'cierre_caja',
            'hash' => Hash::make('9999'),
            'activa' => false,
        ]);

        $claveTaquilla = ClaveOperativa::create([
            'entidad_tipo' => 'taquilla',
            'entidad_id' => $taquilla->id,
            'tipo' => 'cierre_caja',
            'hash' => Hash::make('1234'),
            'activa' => true,
        ]);

        $migration = require database_path('migrations/2026_12_12_000001_move_taquilla_claves_to_ancestor.php');
        $migration->up();

        $banca = $claveBancaInactiva->fresh();

        $this->assertTrue((bool) $banca->activa);
        $this->assertTrue(Hash::check('1234', $banca->hash));
        $this->assertFalse((bool) $claveTaquilla->fresh()->activa);
        $this->assertSame(
            1,
            ClaveOperativa::query()
                ->where('entidad_tipo', 'banca')
                ->where('entidad_id', $banca->entidad_id)
                ->where('tipo', 'cierre_caja')
                ->count(),
        );
    }
}
