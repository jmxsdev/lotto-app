<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Migra la clave legacy de usuarios no-taquilla a la clave operativa de su
 * entidad (operador activo).
 *
 * La fachada `GET/PUT /api/v1/usuarios/clave-cierre` ahora opera sobre la
 * clave de la entidad del usuario; sin este paso, un master/banca con clave
 * legacy vería "sin clave" y su PIN dejaría de servir. Los usuarios de
 * taquilla ya fueron migrados por `2026_12_09_000005`; el chequeo de
 * existencia evita duplicados.
 */
return new class extends Migration
{
    public function up(): void
    {
        $usuarios = DB::table('users')
            ->join('operadores', 'operadores.user_id', '=', 'users.id')
            ->where('operadores.active', true)
            ->whereNotNull('users.clave_cierre')
            ->orderBy('users.id')
            ->get([
                'users.id',
                'users.clave_cierre',
                'operadores.entidad_tipo',
                'operadores.entidad_id',
            ]);

        foreach ($usuarios as $usuario) {
            $existe = DB::table('claves_operativas')
                ->where('entidad_tipo', $usuario->entidad_tipo)
                ->where('entidad_id', (int) $usuario->entidad_id)
                ->where('tipo', 'cierre_caja')
                ->exists();

            if ($existe) {
                continue;
            }

            DB::table('claves_operativas')->insert([
                'entidad_tipo' => $usuario->entidad_tipo,
                'entidad_id' => (int) $usuario->entidad_id,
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
        // No se borran claves migradas: requieren decisión manual.
    }
};
