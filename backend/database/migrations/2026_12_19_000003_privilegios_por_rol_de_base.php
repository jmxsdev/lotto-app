<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Concede los privilegios por rol sobre el esquema ya migrado.
 *
 * Las migraciones no crean roles (eso lo hace el bootstrap con superusuario,
 * `database/sql/crear_roles_de_postgres.sh`): solo aplican los privilegios de
 * `database/sql/database_user_grants.sql` y
 * `database/sql/audit_events_grants.sql`, de modo que el esquema que deja
 * `migrate:fresh` ya tiene a la aplicación sin DDL y sin UPDATE/DELETE sobre
 * `audit_events`.
 *
 * Los dos archivos son la única fuente de verdad de los privilegios: se leen
 * aquí y se sustituyen las variables psql por los roles configurados.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        $this->aplicar('database_user_grants.sql');
        $this->aplicar('audit_events_grants.sql');
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        $roles = $this->roles();
        $app = $this->identificador($roles['rol_app']);
        $retencion = $this->identificador($roles['rol_retencion']);
        $migraciones = $this->identificador($roles['rol_migraciones']);

        DB::unprepared(<<<SQL
            REVOKE ALL ON ALL TABLES IN SCHEMA public FROM {$app};
            REVOKE ALL ON ALL SEQUENCES IN SCHEMA public FROM {$app};
            REVOKE USAGE ON SCHEMA public FROM {$app};
            REVOKE ALL ON ALL TABLES IN SCHEMA public FROM {$retencion};
            REVOKE ALL ON ALL SEQUENCES IN SCHEMA public FROM {$retencion};
            REVOKE USAGE ON SCHEMA public FROM {$retencion};
            ALTER DEFAULT PRIVILEGES FOR ROLE {$migraciones} IN SCHEMA public
                REVOKE ALL ON TABLES FROM {$app};
            ALTER DEFAULT PRIVILEGES FOR ROLE {$migraciones} IN SCHEMA public
                REVOKE ALL ON SEQUENCES FROM {$app};
            SQL);
    }

    private function aplicar(string $archivo): void
    {
        $ruta = database_path('sql/'.$archivo);
        $sql = file_get_contents($ruta);

        if ($sql === false) {
            throw new RuntimeException("No se pudo leer {$ruta}.");
        }

        try {
            DB::unprepared($this->sustituirVariables($sql));
        } catch (QueryException $exception) {
            throw new RuntimeException(
                'No se pudieron aplicar los privilegios de '.$archivo.': '.$exception->getMessage()
                .' Verificá que existan los roles configurados ('
                .implode(', ', array_values($this->roles()))
                .') y, si falta alguno, crealos con `backend/database/sql/crear_roles_de_postgres.sh`.',
                0,
                $exception,
            );
        }
    }

    /**
     * Sustituye las variables psql del archivo por los roles configurados:
     * `:"nombre"` es un identificador y `:'nombre'` un literal.
     */
    private function sustituirVariables(string $sql): string
    {
        $roles = $this->roles();

        $sql = preg_replace_callback(
            '/:"([a-z_]+)"/',
            fn (array $coincidencia): string => $this->identificador($roles[$coincidencia[1]] ?? ''),
            $sql,
        ) ?? $sql;

        return preg_replace_callback(
            "/:'([a-z_]+)'/",
            fn (array $coincidencia): string => $this->literal($roles[$coincidencia[1]] ?? ''),
            $sql,
        ) ?? $sql;
    }

    /**
     * @return array<string, string>
     */
    private function roles(): array
    {
        return [
            'rol_app' => (string) config('database.roles.aplicacion'),
            'rol_migraciones' => (string) config('database.roles.migraciones'),
            'rol_retencion' => (string) config('database.roles.retencion'),
        ];
    }

    private function identificador(string $nombre): string
    {
        if ($nombre === '') {
            throw new RuntimeException('Hay un rol de base de datos sin configurar.');
        }

        return '"'.str_replace('"', '""', $nombre).'"';
    }

    private function literal(string $valor): string
    {
        return "'".str_replace("'", "''", $valor)."'";
    }
};
