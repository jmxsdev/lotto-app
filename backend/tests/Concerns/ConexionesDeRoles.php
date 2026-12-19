<?php

namespace Tests\Concerns;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

/**
 * Conexiones reales con las cuentas de base de datos que usa el sistema.
 *
 * La suite migra con la cuenta de migraciones (la conexión por defecto), así
 * que los privilegios de la aplicación y de la retención se ejercitan abriendo
 * conexiones propias con esas credenciales: son las mismas que usan la API y
 * `audit:archive` en producción.
 *
 * Las dos conexiones se derivan de la conexión por defecto (host, puerto y
 * base, incluido el sufijo que agrega la corrida en paralelo) y solo cambian
 * usuario y contraseña.
 */
trait ConexionesDeRoles
{
    protected const CONEXION_DE_APLICACION = 'cuenta_de_aplicacion';

    protected const CONEXION_DE_RETENCION = 'cuenta_de_retencion';

    /**
     * Registra las dos conexiones con las cuentas reales.
     */
    protected function registrarConexionesDeRoles(): void
    {
        $this->registrarConexionDeRol(
            self::CONEXION_DE_APLICACION,
            (string) config('database.roles.aplicacion'),
            (string) env('DB_APP_PASSWORD', ''),
        );

        $this->registrarConexionDeRol(
            self::CONEXION_DE_RETENCION,
            (string) config('database.roles.retencion'),
            (string) env('DB_RETENTION_PASSWORD', ''),
        );
    }

    protected function conexionDeAplicacion(): Connection
    {
        return DB::connection(self::CONEXION_DE_APLICACION);
    }

    protected function conexionDeRetencion(): Connection
    {
        return DB::connection(self::CONEXION_DE_RETENCION);
    }

    protected function olvidarConexionesDeRoles(): void
    {
        DB::purge(self::CONEXION_DE_APLICACION);
        DB::purge(self::CONEXION_DE_RETENCION);
    }

    private function registrarConexionDeRol(string $nombre, string $rol, string $password): void
    {
        $base = (string) config('database.default');
        $config = config("database.connections.{$base}");
        $config['username'] = $rol;
        $config['password'] = $password;

        config(["database.connections.{$nombre}" => $config]);

        DB::purge($nombre);
    }
}
