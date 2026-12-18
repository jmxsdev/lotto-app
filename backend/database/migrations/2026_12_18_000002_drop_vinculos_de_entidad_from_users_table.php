<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Retira de `users` las cuatro columnas que duplicaban el vínculo del usuario
 * con una entidad del árbol (`banca_id`, `grupo_id`, `agencia_id`,
 * `taquilla_id`).
 *
 * La fuente de verdad de ese vínculo es el operador activo del usuario: la
 * API sigue exponiendo los cuatro identificadores, pero calculados desde
 * `operadores` y la cadena de ancestros de la entidad operada.
 *
 * Reintentable en ambos sentidos: `up()` suelta clave foránea, índice y
 * columna solo cuando existen; `down()` restaura únicamente el esquema
 * (columnas nullable con su clave foránea e índice) y no reconstruye datos,
 * porque el vínculo vigente vive en `operadores`.
 */
return new class extends Migration
{
    /**
     * Columnas retiradas, en orden de dependencia de sus índices.
     *
     * @var array<int, string>
     */
    private const COLUMNAS = ['banca_id', 'grupo_id', 'agencia_id', 'taquilla_id'];

    /**
     * Columnas que además llevaban índice propio además del que crea la clave
     * foránea.
     *
     * @var array<int, string>
     */
    private const COLUMNAS_CON_INDICE_PROPIO = ['agencia_id'];

    public function up(): void
    {
        foreach (self::COLUMNAS as $columna) {
            $this->soltarClaveForanea($columna);
            $this->soltarIndices($columna);
            $this->soltarColumna($columna);
        }
    }

    public function down(): void
    {
        foreach (self::COLUMNAS as $columna) {
            $this->restaurarColumna($columna);
        }
    }

    private function soltarClaveForanea(string $columna): void
    {
        $nombre = $this->nombreClaveForanea($columna);

        if (! $this->existeClaveForanea($nombre)) {
            return;
        }

        Schema::table('users', function (Blueprint $table) use ($nombre): void {
            $table->dropForeign($nombre);
        });
    }

    private function soltarIndices(string $columna): void
    {
        foreach ($this->nombresDeIndice($columna) as $nombre) {
            if (! Schema::hasIndex('users', $nombre)) {
                continue;
            }

            Schema::table('users', function (Blueprint $table) use ($nombre): void {
                $table->dropIndex($nombre);
            });
        }
    }

    private function soltarColumna(string $columna): void
    {
        if (! Schema::hasColumn('users', $columna)) {
            return;
        }

        Schema::table('users', function (Blueprint $table) use ($columna): void {
            $table->dropColumn($columna);
        });
    }

    private function restaurarColumna(string $columna): void
    {
        if (Schema::hasColumn('users', $columna)) {
            return;
        }

        Schema::table('users', function (Blueprint $table) use ($columna): void {
            $table->foreignId($columna)->nullable()->constrained()->nullOnDelete();
        });

        if (! in_array($columna, self::COLUMNAS_CON_INDICE_PROPIO, true)) {
            return;
        }

        Schema::table('users', function (Blueprint $table) use ($columna): void {
            $table->index($columna);
        });
    }

    private function nombreClaveForanea(string $columna): string
    {
        return 'users_'.$columna.'_foreign';
    }

    /**
     * @return array<int, string>
     */
    private function nombresDeIndice(string $columna): array
    {
        return [
            'users_'.$columna.'_index',
            $this->nombreClaveForanea($columna),
        ];
    }

    private function existeClaveForanea(string $nombre): bool
    {
        foreach (Schema::getForeignKeys('users') as $clave) {
            if (($clave['name'] ?? null) === $nombre) {
                return true;
            }
        }

        return false;
    }
};
