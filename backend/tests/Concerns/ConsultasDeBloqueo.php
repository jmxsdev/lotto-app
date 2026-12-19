<?php

namespace Tests\Concerns;

/**
 * Lectura de sentencias de bloqueo sin depender de cómo el motor entrecomilla
 * los identificadores.
 *
 * Las probes de orden de bloqueos afirman el comportamiento (qué tabla se
 * bloquea, con qué cláusula y en qué orden), no la forma del SQL de un motor
 * concreto: MySQL entrecomilla con backticks y PostgreSQL con comillas dobles.
 */
trait ConsultasDeBloqueo
{
    /**
     * ¿La sentencia lee la tabla indicada?
     */
    protected function consultaLeeTabla(string $sql, string $tabla): bool
    {
        return preg_match('/from\s+["`]'.preg_quote($tabla, '/').'["`]/', $sql) === 1;
    }

    /**
     * ¿La sentencia toma un lock de fila (exclusivo o compartido)?
     */
    protected function consultaTomaLockDeFila(string $sql): bool
    {
        return preg_match('/for update|for share|lock in share mode/', $sql) === 1;
    }

    /**
     * ¿La sentencia toma un lock exclusivo de fila?
     */
    protected function consultaTomaLockExclusivo(string $sql): bool
    {
        return str_contains($sql, 'for update');
    }
}
