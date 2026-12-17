<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Marca de desactivación por ancestro en grupos, agencias y taquillas.
 *
 * El par (`desactivado_por_tipo`, `desactivado_por_id`) registra qué ancestro
 * alcanzó a la entidad con su corte. Es un registro de origen, no un gate: el
 * activo efectivo se sigue resolviendo en runtime con la cadena de flags
 * propios, así que el flag `active` de cada descendiente queda intacto.
 *
 * - Ambas columnas son nulas o ambas tienen valor; `desactivado_por_tipo` es
 *   `banca`, `grupo` o `agencia` (la taquilla es hoja: nunca origina una marca).
 * - Sin clave foránea: el par es polimórfico sobre tres tablas ancestro y los
 *   ids colisionan entre ellas, por eso el tipo viaja junto al id.
 * - `bancas` no recibe la marca: ningún ancestro con toggle la desactivaría.
 *
 * `up()` y `down()` leen el estado real del esquema antes de cada paso (si cada
 * columna y el índice ya existen en cada tabla). El DDL de MySQL no es
 * transaccional: si un ALTER falla a mitad, la migración queda sin registrar y
 * el esquema a medio aplicar (una tabla alterada y las otras no). Con esas
 * verificaciones el reintento de `migrate` completa solo lo que falta en vez
 * de volver a fallar, y `down()` también revierte un estado parcial.
 *
 * No se editan las migraciones `create_*` históricas: esta migración es
 * posterior y se aplica igual con `migrate` que con `migrate:fresh --seed`.
 */
return new class extends Migration
{
    /**
     * @var array<int, string>
     */
    private const TABLAS = ['grupos', 'agencias', 'taquillas'];

    /**
     * Columnas de la marca, en el mismo orden del índice compuesto.
     *
     * @var array<int, string>
     */
    private const COLUMNAS = ['desactivado_por_tipo', 'desactivado_por_id'];

    public function up(): void
    {
        foreach (self::TABLAS as $tabla) {
            $this->agregarMarcasFaltantes($tabla);
        }
    }

    public function down(): void
    {
        foreach (self::TABLAS as $tabla) {
            $this->quitarMarcasPresentes($tabla);
        }
    }

    /**
     * Agrega en la tabla solo las columnas y el índice que todavía no existen.
     */
    private function agregarMarcasFaltantes(string $tabla): void
    {
        $faltaTipo = ! Schema::hasColumn($tabla, 'desactivado_por_tipo');
        $faltaId = ! Schema::hasColumn($tabla, 'desactivado_por_id');

        if ($faltaTipo || $faltaId) {
            Schema::table($tabla, function (Blueprint $table) use ($faltaTipo, $faltaId): void {
                if ($faltaTipo) {
                    $table->string('desactivado_por_tipo', 32)->nullable();
                }

                if ($faltaId) {
                    $table->unsignedBigInteger('desactivado_por_id')->nullable();
                }
            });
        }

        if (! Schema::hasIndex($tabla, self::COLUMNAS)) {
            Schema::table($tabla, function (Blueprint $table): void {
                $table->index(self::COLUMNAS);
            });
        }
    }

    /**
     * Quita de la tabla solo el índice y las columnas que existen.
     */
    private function quitarMarcasPresentes(string $tabla): void
    {
        foreach ($this->indicesDeMarca($tabla) as $indice) {
            Schema::table($tabla, function (Blueprint $table) use ($indice): void {
                $table->dropIndex($indice);
            });
        }

        $presentes = array_values(array_filter(
            self::COLUMNAS,
            fn (string $columna): bool => Schema::hasColumn($tabla, $columna),
        ));

        if ($presentes !== []) {
            Schema::table($tabla, function (Blueprint $table) use ($presentes): void {
                $table->dropColumn($presentes);
            });
        }
    }

    /**
     * Índices que cubren exactamente las dos columnas de la marca.
     *
     * @return array<int, string>
     */
    private function indicesDeMarca(string $tabla): array
    {
        return collect(Schema::getIndexes($tabla))
            ->filter(fn (array $indice): bool => ($indice['columns'] ?? []) === self::COLUMNAS)
            ->pluck('name')
            ->all();
    }
};
