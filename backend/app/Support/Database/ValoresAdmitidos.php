<?php

namespace App\Support\Database;

use Illuminate\Support\Facades\DB;

/**
 * Reemplaza el conjunto de valores admitidos de una columna de texto.
 *
 * La columna nace con su conjunto inicial y cada migración que lo amplía o
 * lo recorta pasa por acá, para que la regla quede escrita una sola vez y
 * valga igual en los motores soportados:
 *
 * - PostgreSQL: la columna es `varchar` y el conjunto vive en una restricción
 *   `CHECK` con nombre determinista; se sueltan solo las restricciones de
 *   valores previas (las de longitud se conservan) antes de fijar la nueva, y
 *   una columna `citext` conserva su tipo.
 * - MySQL/MariaDB: el conjunto vive en el tipo `ENUM` de la columna.
 */
final class ValoresAdmitidos
{
    /**
     * @param  array<int, string>  $valores
     */
    public static function reemplazar(
        string $tabla,
        string $columna,
        array $valores,
        ?string $porDefecto = null,
        bool $admiteNulos = true,
    ): void {
        $conexion = DB::connection();

        if ($conexion->getDriverName() === 'pgsql') {
            self::reemplazarEnPostgres($tabla, $columna, $valores, $porDefecto, $admiteNulos);

            return;
        }

        $conexion->statement(sprintf(
            'ALTER TABLE %s MODIFY COLUMN %s ENUM(%s) %s%s',
            self::identificadorMysql($tabla),
            self::identificadorMysql($columna),
            self::listaDeValores($valores),
            $admiteNulos ? 'NULL' : 'NOT NULL',
            $porDefecto === null ? '' : ' DEFAULT '.self::literal($porDefecto),
        ));
    }

    /**
     * @param  array<int, string>  $valores
     */
    private static function reemplazarEnPostgres(
        string $tabla,
        string $columna,
        array $valores,
        ?string $porDefecto,
        bool $admiteNulos,
    ): void {
        $conexion = DB::connection();
        $tablaIdentificada = self::identificador($tabla);
        $columnaIdentificada = self::identificador($columna);

        foreach (self::restriccionesDeLaColumna($tabla, $columna) as $restriccion) {
            $conexion->statement(
                "ALTER TABLE {$tablaIdentificada} DROP CONSTRAINT IF EXISTS ".self::identificador($restriccion)
            );
        }

        $tipo = self::tipoDeLaColumna($tabla, $columna) === 'citext' ? 'citext' : 'varchar(255)';

        $conexion->statement(
            "ALTER TABLE {$tablaIdentificada} ALTER COLUMN {$columnaIdentificada} TYPE {$tipo} USING {$columnaIdentificada}::{$tipo}"
        );

        $conexion->statement(
            "ALTER TABLE {$tablaIdentificada} ALTER COLUMN {$columnaIdentificada} "
            .($admiteNulos ? 'DROP NOT NULL' : 'SET NOT NULL')
        );

        $conexion->statement(
            "ALTER TABLE {$tablaIdentificada} ALTER COLUMN {$columnaIdentificada} "
            .($porDefecto === null ? 'DROP DEFAULT' : 'SET DEFAULT '.self::literal($porDefecto))
        );

        $conexion->statement(sprintf(
            'ALTER TABLE %s ADD CONSTRAINT %s CHECK (%s IN (%s))',
            $tablaIdentificada,
            self::identificador("{$tabla}_{$columna}_valores_admitidos"),
            $columnaIdentificada,
            self::listaDeValores($valores),
        ));
    }

    /**
     * Restricciones `CHECK` vigentes sobre la columna, en el esquema actual.
     *
     * @return array<int, string>
     */
    /**
     * Restricciones de valores vigentes sobre la columna. Las de longitud
     * (`char_length`) no son de valores: pertenecen a otra regla (p. ej. el
     * límite de una columna `citext`) y reemplazar el conjunto no debe
     * borrarlas.
     *
     * @return array<int, string>
     */
    private static function restriccionesDeLaColumna(string $tabla, string $columna): array
    {
        $filas = DB::connection()->select(
            <<<'SQL'
            SELECT DISTINCT con.conname AS nombre, pg_get_constraintdef(con.oid) AS definicion
            FROM pg_constraint con
            INNER JOIN pg_class rel ON rel.oid = con.conrelid
            INNER JOIN pg_namespace nsp ON nsp.oid = rel.relnamespace
            INNER JOIN pg_attribute att ON att.attrelid = rel.oid AND att.attnum = ANY (con.conkey)
            WHERE con.contype = 'c'
              AND nsp.nspname = current_schema()
              AND rel.relname = ?
              AND att.attname = ?
            SQL,
            [$tabla, $columna],
        );

        return array_values(array_map(
            static fn (object $fila): string => (string) $fila->nombre,
            array_filter($filas, static fn (object $fila): bool => ! str_contains((string) $fila->definicion, 'char_length')),
        ));
    }

    /**
     * Tipo actual de la columna en PostgreSQL (`citext`, `character varying(n)`, …).
     */
    private static function tipoDeLaColumna(string $tabla, string $columna): string
    {
        $fila = DB::connection()->selectOne(
            <<<'SQL'
            SELECT format_type(att.atttypid, att.atttypmod) AS tipo
            FROM pg_attribute att
            INNER JOIN pg_class rel ON rel.oid = att.attrelid
            INNER JOIN pg_namespace nsp ON nsp.oid = rel.relnamespace
            WHERE nsp.nspname = current_schema()
              AND rel.relname = ?
              AND att.attname = ?
            SQL,
            [$tabla, $columna],
        );

        return $fila === null ? '' : (string) $fila->tipo;
    }

    /**
     * @param  array<int, string>  $valores
     */
    private static function listaDeValores(array $valores): string
    {
        return implode(', ', array_map(static fn (string $valor): string => self::literal($valor), $valores));
    }

    private static function literal(string $valor): string
    {
        return "'".str_replace("'", "''", $valor)."'";
    }

    private static function identificador(string $nombre): string
    {
        return '"'.str_replace('"', '""', $nombre).'"';
    }

    private static function identificadorMysql(string $nombre): string
    {
        return '`'.str_replace('`', '``', $nombre).'`';
    }
}
