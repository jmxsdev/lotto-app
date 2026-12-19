<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Garantiza en la base que `audit_events` sea de solo agregado.
 *
 * MySQL/MariaDB usan `SIGNAL`; PostgreSQL usa `RAISE EXCEPTION`. La guarda de
 * DELETE solo deja pasar la purga de retención cuando se cumplen dos cosas a
 * la vez: la transacción activó el bypass (`SET LOCAL audit.retention = 'on'`,
 * equivalente transaccional de la variable de sesión de MySQL) y la sesión
 * pertenece a la cuenta de retención. El bypass no se puede auto-servir desde
 * otra cuenta, ni siquiera desde una con privilegios sobre la tabla.
 *
 * Los demás motores se saltan: no tienen bypass por transacción.
 */
return new class extends Migration
{
    public function up(): void
    {
        $driver = DB::getDriverName();

        if ($driver === 'pgsql') {
            $this->crearGuardasPostgres();

            return;
        }

        if ($driver !== 'mysql') {
            return;
        }

        $this->createTrigger(
            'CREATE TRIGGER audit_events_no_update BEFORE UPDATE ON audit_events '
            ."FOR EACH ROW SIGNAL SQLSTATE '45000' "
            ."SET MESSAGE_TEXT = 'audit_events is append-only'"
        );

        $this->createTrigger(
            'CREATE TRIGGER audit_events_no_delete BEFORE DELETE ON audit_events '
            .'FOR EACH ROW BEGIN IF COALESCE(@audit_retention, 0) <> 1 THEN '
            ."SIGNAL SQLSTATE '45000' "
            ."SET MESSAGE_TEXT = 'audit_events is append-only'; "
            .'END IF; END'
        );
    }

    public function down(): void
    {
        $driver = DB::getDriverName();

        if ($driver === 'pgsql') {
            DB::unprepared('DROP TRIGGER IF EXISTS audit_events_no_update ON audit_events');
            DB::unprepared('DROP TRIGGER IF EXISTS audit_events_no_delete ON audit_events');
            DB::unprepared('DROP FUNCTION IF EXISTS audit_events_rechaza_actualizacion()');
            DB::unprepared('DROP FUNCTION IF EXISTS audit_events_rechaza_borrado()');

            return;
        }

        if ($driver !== 'mysql') {
            return;
        }

        DB::unprepared('DROP TRIGGER IF EXISTS audit_events_no_update');
        DB::unprepared('DROP TRIGGER IF EXISTS audit_events_no_delete');
    }

    private function crearGuardasPostgres(): void
    {
        $rolRetencion = (string) config('database.roles.retencion');

        if ($rolRetencion === '') {
            throw new RuntimeException('Falta configurar el rol de retención (database.roles.retencion).');
        }

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION audit_events_rechaza_actualizacion() RETURNS trigger AS $$
            BEGIN
                RAISE EXCEPTION 'audit_events is append-only';
            END;
            $$ LANGUAGE plpgsql
            SQL);

        DB::unprepared(sprintf(<<<'SQL'
            CREATE OR REPLACE FUNCTION audit_events_rechaza_borrado() RETURNS trigger AS $$
            BEGIN
                IF COALESCE(current_setting('audit.retention', true), 'off') <> 'on' THEN
                    RAISE EXCEPTION 'audit_events is append-only';
                END IF;

                IF current_user <> %1$s OR session_user <> %1$s THEN
                    RAISE EXCEPTION 'audit_events is append-only: solo la cuenta de retención puede borrar';
                END IF;

                RETURN OLD;
            END;
            $$ LANGUAGE plpgsql
            SQL, $this->literal($rolRetencion)));

        DB::unprepared(
            'CREATE TRIGGER audit_events_no_update BEFORE UPDATE ON audit_events '
            .'FOR EACH ROW EXECUTE FUNCTION audit_events_rechaza_actualizacion()'
        );

        DB::unprepared(
            'CREATE TRIGGER audit_events_no_delete BEFORE DELETE ON audit_events '
            .'FOR EACH ROW EXECUTE FUNCTION audit_events_rechaza_borrado()'
        );
    }

    private function literal(string $valor): string
    {
        return "'".str_replace("'", "''", $valor)."'";
    }

    private function createTrigger(string $sql): void
    {
        try {
            DB::unprepared($sql);
        } catch (QueryException $exception) {
            if (str_contains($exception->getMessage(), 'log_bin_trust_function_creators')) {
                throw new RuntimeException(
                    'MySQL rechazó el trigger append-only: el binlog está activo y el usuario no tiene SUPER. '
                    .'Ejecuta `SET GLOBAL log_bin_trust_function_creators = 1;` como root (o configura '
                    .'log_bin_trust_function_creators=1 en my.cnf) y vuelve a migrar. En producción usa un '
                    .'usuario de migración privilegiado o habilita la variable; las grants del usuario de la app '
                    .'siguen siendo la primera barrera.',
                    0,
                    $exception,
                );
            }

            throw $exception;
        }
    }
};
