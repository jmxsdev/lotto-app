<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Identificadores y códigos que la base compara sin distinguir mayúsculas.
 *
 * Con la collation insensible de MySQL un único sobre texto y una búsqueda
 * textual ignoraban el caso; en PostgreSQL el `varchar` por defecto distingue.
 * Estas columnas pasan a `citext` para conservar el comportamiento: el mismo
 * valor en otro caso se sigue encontrando y sigue chocando contra el único.
 *
 * `citext` no admite modificador de longitud, así que cada columna conserva su
 * límite original con un `CHECK (char_length(...) <= N)`: el contrato que
 * tenía en MySQL (rechazar textos más largos) sigue vigente, y el `down()`
 * vuelve a `varchar(N)` sin poder fallar por un valor fuera de rango.
 *
 * Los vocabularios cerrados (estados, monedas, tipos de entidad) no entran:
 * sus valores vienen de listas literales y una variante de caso no puede
 * llegar a la base.
 */
return new class extends Migration
{
    /**
     * @var array<int, array{0: string, 1: string, 2: string}> tabla, columna y tipo original
     */
    private const COLUMNAS = [
        ['users', 'email', 'varchar(191)'],
        ['tickets', 'ticket_code', 'varchar(20)'],
        ['apuestas', 'ticket_code', 'varchar(20)'],
        ['juegos', 'slug', 'varchar(191)'],
        ['tipos_juego', 'codigo', 'varchar(64)'],
        ['configuraciones', 'key', 'varchar(191)'],
        ['configuraciones_entidad', 'clave', 'varchar(64)'],
        ['releases', 'version', 'varchar(191)'],
        ['personal_access_tokens', 'token', 'varchar(64)'],
        ['bancas', 'code', 'varchar(191)'],
        ['grupos', 'code', 'varchar(191)'],
        ['agencias', 'code', 'varchar(191)'],
        ['taquillas', 'code', 'varchar(191)'],
        ['taquillas', 'activation_code', 'varchar(191)'],
        ['taquillas', 'device_fingerprint', 'varchar(191)'],
        ['masters', 'code', 'varchar(191)'],
        ['super_masters', 'code', 'varchar(191)'],
        ['audit_events', 'event_uuid', 'varchar(64)'],
        ['permissions', 'name', 'varchar(100)'],
        ['permissions', 'guard_name', 'varchar(100)'],
        ['roles', 'name', 'varchar(100)'],
        ['roles', 'guard_name', 'varchar(100)'],
        ['juego_opciones', 'value', 'varchar(191)'],
        ['resultados', 'hora_sorteo', 'varchar(191)'],
        ['claves_operativas', 'tipo', 'varchar(32)'],
    ];

    public function up(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement('CREATE EXTENSION IF NOT EXISTS citext');

        foreach (self::COLUMNAS as [$tabla, $columna, $tipoOriginal]) {
            $this->exigirColumna($tabla, $columna);

            DB::statement(sprintf(
                'ALTER TABLE %s ALTER COLUMN %s TYPE citext USING %s::citext',
                $tabla,
                $columna,
                $columna,
            ));

            $longitud = $this->longitudDe($tipoOriginal);

            if ($longitud === null) {
                continue;
            }

            DB::statement(sprintf(
                'ALTER TABLE %s DROP CONSTRAINT IF EXISTS %s',
                $tabla,
                $this->nombreDeRestriccion($tabla, $columna),
            ));

            DB::statement(sprintf(
                'ALTER TABLE %s ADD CONSTRAINT %s CHECK (char_length(%s) <= %d)',
                $tabla,
                $this->nombreDeRestriccion($tabla, $columna),
                $columna,
                $longitud,
            ));
        }
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        foreach (self::COLUMNAS as [$tabla, $columna, $tipoOriginal]) {
            $this->exigirColumna($tabla, $columna);

            DB::statement(sprintf(
                'ALTER TABLE %s DROP CONSTRAINT IF EXISTS %s',
                $tabla,
                $this->nombreDeRestriccion($tabla, $columna),
            ));

            DB::statement(sprintf(
                'ALTER TABLE %s ALTER COLUMN %s TYPE %s USING %s::%s',
                $tabla,
                $columna,
                $tipoOriginal,
                $columna,
                $tipoOriginal,
            ));
        }
    }

    /**
     * Una columna del inventario que no exista es un error del inventario, no
     * un caso a omitir en silencio: si falta, la migración falla.
     */
    private function exigirColumna(string $tabla, string $columna): void
    {
        if (! Schema::hasTable($tabla) || ! Schema::hasColumn($tabla, $columna)) {
            throw new RuntimeException(
                "La columna {$tabla}.{$columna} del inventario de identificadores insensibles no existe."
            );
        }
    }

    private function longitudDe(string $tipoOriginal): ?int
    {
        if (preg_match('/^varchar\((\d+)\)$/i', $tipoOriginal, $coincidencias) !== 1) {
            return null;
        }

        return (int) $coincidencias[1];
    }

    private function nombreDeRestriccion(string $tabla, string $columna): string
    {
        return $tabla.'_'.$columna.'_longitud_maxima';
    }
};
