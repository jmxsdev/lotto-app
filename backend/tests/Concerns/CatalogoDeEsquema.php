<?php

namespace Tests\Concerns;

use Illuminate\Support\Facades\DB;

/**
 * Nombre del esquema (PostgreSQL) o de la base (MySQL) donde vive el catálogo
 * que consultan las pruebas de esquema.
 *
 * `information_schema` es común a los dos motores, pero el nombre del
 * contenedor cambia: en PostgreSQL es el esquema del `search_path` y en MySQL
 * es la base de datos.
 */
trait CatalogoDeEsquema
{
    protected function esquemaActual(): string
    {
        $conexion = DB::connection();

        if ($conexion->getDriverName() === 'pgsql') {
            return (string) ($conexion->getConfig('search_path') ?: 'public');
        }

        return (string) $conexion->getDatabaseName();
    }
}
