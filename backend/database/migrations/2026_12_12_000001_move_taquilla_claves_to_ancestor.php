<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Mueve las claves de cierre de taquilla al ancestro más cercano sin clave
 * activa. La taquilla no debe tener clave propia: el cierre usa la de su
 * cadena (agencia → grupo → banca → master → super_master).
 *
 * En una base nueva no hay filas y la migración es un no-op. Las filas de
 * taquilla se desactivan en lugar de borrarse para conservar el histórico.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function (): void {
            $claves = DB::table('claves_operativas')
                ->where('entidad_tipo', 'taquilla')
                ->where('tipo', 'cierre_caja')
                ->where('activa', true)
                ->lockForUpdate()
                ->get();

            foreach ($claves as $clave) {
                $destino = $this->ancestroSinClave((int) $clave->entidad_id);

                if ($destino !== null) {
                    // El unique (entidad_tipo, entidad_id, tipo) impide insertar
                    // si el destino ya tiene una fila inactiva: se reactiva y
                    // se reemplaza el hash.
                    $existente = DB::table('claves_operativas')
                        ->where('entidad_tipo', $destino[0])
                        ->where('entidad_id', $destino[1])
                        ->where('tipo', 'cierre_caja')
                        ->first(['id']);

                    if ($existente !== null) {
                        DB::table('claves_operativas')
                            ->where('id', $existente->id)
                            ->update([
                                'hash' => $clave->hash,
                                'activa' => true,
                                'updated_by' => $clave->updated_by,
                                'updated_at' => now(),
                            ]);
                    } else {
                        DB::table('claves_operativas')->insert([
                            'entidad_tipo' => $destino[0],
                            'entidad_id' => $destino[1],
                            'tipo' => 'cierre_caja',
                            'hash' => $clave->hash,
                            'activa' => true,
                            'created_by' => $clave->created_by,
                            'updated_by' => $clave->updated_by,
                            'created_at' => now(),
                            'updated_at' => now(),
                        ]);
                    }
                }

                DB::table('claves_operativas')
                    ->where('id', $clave->id)
                    ->update(['activa' => false, 'updated_at' => now()]);
            }
        });
    }

    public function down(): void
    {
        // No se revierte: la clave quedó movida a un ancestro y la fila de
        // taquilla se conserva inactiva para auditoría.
    }

    /**
     * @return array{0: string, 1: int}|null
     */
    private function ancestroSinClave(int $taquillaId): ?array
    {
        $taquilla = DB::table('taquillas')
            ->where('id', $taquillaId)
            ->first(['grupo_id', 'agencia_id']);

        if ($taquilla === null) {
            return null;
        }

        $cadena = [];

        if ($taquilla->agencia_id !== null) {
            $cadena[] = ['agencia', (int) $taquilla->agencia_id];
        }

        if ($taquilla->grupo_id !== null) {
            $cadena[] = ['grupo', (int) $taquilla->grupo_id];

            $bancaId = DB::table('grupos')->where('id', $taquilla->grupo_id)->value('banca_id');

            if ($bancaId !== null) {
                $cadena[] = ['banca', (int) $bancaId];

                $masterId = DB::table('bancas')->where('id', $bancaId)->value('master_id');

                if ($masterId !== null) {
                    $cadena[] = ['master', (int) $masterId];

                    $superId = DB::table('masters')->where('id', $masterId)->value('super_master_id');

                    if ($superId !== null) {
                        $cadena[] = ['super_master', (int) $superId];
                    }
                }
            }
        }

        foreach ($cadena as [$tipo, $id]) {
            $existe = DB::table('claves_operativas')
                ->where('entidad_tipo', $tipo)
                ->where('entidad_id', $id)
                ->where('tipo', 'cierre_caja')
                ->where('activa', true)
                ->exists();

            if (! $existe) {
                return [$tipo, $id];
            }
        }

        return null;
    }
};
