<?php

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\ConexionesDeRoles;
use Tests\TestCase;

/**
 * El bypass de retención es transaccional y está atado a la cuenta de
 * retención: solo vale dentro de la transacción que lo activa, no sobrevive
 * al commit, no se filtra a otra sesión de la misma cuenta y no lo puede
 * activar la cuenta de aplicación.
 *
 * Se ejercita con conexiones reales y datos confirmados (fuera de la
 * transacción del test), porque la semántica que se afirma es justamente la
 * de los límites de una transacción.
 */
class AuditoriaBypassDeRetencionTest extends TestCase
{
    use ConexionesDeRoles;
    use RefreshDatabase;

    private const CONEXION_DE_RETENCION_ALTERNA = 'retencion_alterna';

    /** @var array<int, int> */
    private array $eventosCreados = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->registrarConexionesDeRoles();
        $this->registrarConexionDeRetencionAlterna();
    }

    protected function tearDown(): void
    {
        $this->borrarEventosCreados();

        DB::purge(self::CONEXION_DE_RETENCION_ALTERNA);
        $this->olvidarConexionesDeRoles();

        parent::tearDown();
    }

    public function test_el_bypass_no_sobrevive_al_commit(): void
    {
        $borrado = $this->crearEvento();
        $intacto = $this->crearEvento();

        $retencion = $this->conexionDeRetencion();

        $retencion->transaction(function () use ($retencion, $borrado): void {
            $retencion->statement("SET LOCAL audit.retention = 'on'");

            $this->assertSame(1, $retencion->table('audit_events')->where('id', $borrado)->delete());
        });

        $this->assertSame(0, $this->contarEnAplicacion($borrado), 'El evento borrado dentro de la transacción no debe existir.');

        // Fuera de la transacción de retención el bypass ya no vale.
        $this->assertRechazaBorrado($retencion, $intacto, 'P0001');
        $this->assertSame(1, $this->contarEnAplicacion($intacto));
    }

    public function test_el_bypass_no_se_filtra_a_otra_sesion_de_la_misma_cuenta(): void
    {
        $evento = $this->crearEvento();

        $retencion = $this->conexionDeRetencion();
        $retencion->beginTransaction();
        $retencion->statement("SET LOCAL audit.retention = 'on'");

        try {
            // Otra sesión de la misma cuenta no hereda el bypass ajeno.
            $this->assertRechazaBorrado(
                DB::connection(self::CONEXION_DE_RETENCION_ALTERNA),
                $evento,
                'P0001',
            );
        } finally {
            $retencion->rollBack();
        }

        $this->assertSame(1, $this->contarEnAplicacion($evento));
    }

    public function test_la_cuenta_de_aplicacion_no_puede_activar_el_bypass(): void
    {
        $evento = $this->crearEvento();
        $aplicacion = $this->conexionDeAplicacion();

        $aplicacion->beginTransaction();

        try {
            $aplicacion->statement("SET LOCAL audit.retention = 'on'");
            $aplicacion->table('audit_events')->where('id', $evento)->delete();
            $this->fail('La cuenta de aplicación no debía poder borrar eventos de auditoría.');
        } catch (QueryException $excepcion) {
            $this->assertSame('42501', (string) ($excepcion->errorInfo[0] ?? ''), $excepcion->getMessage());
        } finally {
            $aplicacion->rollBack();
        }

        $this->assertSame(1, $this->contarEnAplicacion($evento));
    }

    private function registrarConexionDeRetencionAlterna(): void
    {
        $base = (string) config('database.default');
        $config = config("database.connections.{$base}");
        $config['username'] = (string) config('database.roles.retencion');
        $config['password'] = (string) env('DB_RETENTION_PASSWORD', '');

        config(['database.connections.'.self::CONEXION_DE_RETENCION_ALTERNA => $config]);

        DB::purge(self::CONEXION_DE_RETENCION_ALTERNA);
    }

    private function assertRechazaBorrado($conexion, int $id, string $codigoEsperado): void
    {
        try {
            $conexion->table('audit_events')->where('id', $id)->delete();
            $this->fail('La guarda append-only debía rechazar el borrado.');
        } catch (QueryException $excepcion) {
            $this->assertSame(
                $codigoEsperado,
                (string) ($excepcion->errorInfo[0] ?? ''),
                $excepcion->getMessage(),
            );
        }
    }

    private function crearEvento(): int
    {
        $id = (int) $this->conexionDeAplicacion()->table('audit_events')->insertGetId([
            'event_uuid' => (string) Str::uuid(),
            'schema_version' => 1,
            'occurred_at' => now()->utc()->format('Y-m-d H:i:s'),
            'actor_type' => 'system',
            'action' => 'game.updated',
            'entity_type' => 'juego',
            'entity_id' => 1,
        ]);

        $this->eventosCreados[] = $id;

        return $id;
    }

    private function contarEnAplicacion(int $id): int
    {
        return $this->conexionDeAplicacion()->table('audit_events')->where('id', $id)->count();
    }

    private function borrarEventosCreados(): void
    {
        if ($this->eventosCreados === []) {
            return;
        }

        $retencion = $this->conexionDeRetencion();

        $retencion->transaction(function () use ($retencion): void {
            $retencion->statement("SET LOCAL audit.retention = 'on'");
            $retencion->table('audit_events')->whereIn('id', $this->eventosCreados)->delete();
        });

        $this->eventosCreados = [];
    }
}
