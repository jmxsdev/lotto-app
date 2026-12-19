<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Guardián de la corrida: si la suite no está ejercitando PostgreSQL, la
 * unidad no está verificada. Estas comprobaciones no se saltan en ningún
 * motor: fallan.
 */
class MotorDeLaCorridaTest extends TestCase
{
    public function test_la_corrida_ejercita_postgresql(): void
    {
        $this->assertSame(
            'pgsql',
            DB::connection()->getDriverName(),
            'La suite debe correr contra PostgreSQL: es el motor de esta unidad.',
        );

        $this->assertStringContainsString(
            'PostgreSQL',
            (string) DB::selectOne('SELECT version() AS version')->version,
        );
    }

    public function test_la_conexion_de_retencion_resuelve_postgresql_y_conecta(): void
    {
        $retencion = DB::connection('audit_retention');

        $this->assertSame('pgsql', $retencion->getDriverName());
        $this->assertSame(
            (string) config('database.roles.retencion'),
            (string) $retencion->getConfig('username'),
            'La retención debe usar su propia cuenta, no la de la aplicación.',
        );

        $this->assertSame(1, (int) $retencion->selectOne('SELECT 1 AS valor')->valor);
    }
}
