<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Migra la clave de cierre legacy por usuario a la clave propia de su taquilla.
 *
 * Solo aplica a usuarios de taquilla. Las claves de banca/master/super no se
 * usan para la taquilla y quedan como legacy hasta F4.
 */
return new class extends Migration
{
    public function up(): void
    {
        $usuarios = DB::table('users')
            ->whereNotNull('clave_cierre')
            ->whereNotNull('taquilla_id')
            ->orderBy('id')
            ->get(['id', 'taquilla_id', 'clave_cierre']);

        foreach ($usuarios as $usuario) {
            $existe = DB::table('claves_operativas')
                ->where('entidad_tipo', 'taquilla')
                ->where('entidad_id', (int) $usuario->taquilla_id)
                ->where('tipo', 'cierre_caja')
                ->exists();

            if ($existe) {
                continue;
            }

            DB::table('claves_operativas')->insert([
                'entidad_tipo' => 'taquilla',
                'entidad_id' => (int) $usuario->taquilla_id,
                'tipo' => 'cierre_caja',
                'hash' => $usuario->clave_cierre,
                'activa' => true,
                'created_by' => (int) $usuario->id,
                'updated_by' => (int) $usuario->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        // No se borran claves migradas: la columna legacy sigue siendo la
        // fuente histórica. Un rollback de datos requiere decisión manual.
    }
};
