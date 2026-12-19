<?php

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\ConexionesDeRoles;
use Tests\TestCase;

/**
 * Los privilegios de base de datos sostienen el append-only de auditoría.
 *
 * Cada comprobación se hace con la cuenta real: la de aplicación (DML, sin
 * DDL), la de retención y la de migraciones. No se leen catálogos para
 * declarar que un permiso existe: se intenta la operación y se afirma el
 * código SQLSTATE con el que PostgreSQL la rechaza.
 */
class PrivilegiosDeRolesDeBaseTest extends TestCase
{
    use ConexionesDeRoles;
    use RefreshDatabase;

    /** @var array<int, int> */
    private array $eventosCreados = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->registrarConexionesDeRoles();
    }

    protected function tearDown(): void
    {
        $this->borrarEventosCreados();
        $this->olvidarConexionesDeRoles();

        parent::tearDown();
    }

    public function test_la_cuenta_de_aplicacion_no_puede_borrar_eventos_de_auditoria(): void
    {
        $evento = $this->crearEvento();

        $this->assertRechazado(
            fn () => $this->conexionDeAplicacion()->table('audit_events')->where('id', $evento)->delete(),
            '42501',
        );

        $this->assertSame(1, $this->contar($evento));
    }

    public function test_el_bypass_de_retencion_no_le_sirve_a_la_cuenta_de_aplicacion(): void
    {
        $evento = $this->crearEvento();
        $aplicacion = $this->conexionDeAplicacion();

        $this->assertRechazado(function () use ($aplicacion, $evento): void {
            $aplicacion->beginTransaction();
            $aplicacion->statement("SET LOCAL audit.retention = 'on'");
            $aplicacion->table('audit_events')->where('id', $evento)->delete();
        }, '42501');

        $this->assertSame(1, $this->contar($evento));
    }

    public function test_la_cuenta_de_aplicacion_no_puede_actualizar_eventos_de_auditoria(): void
    {
        $evento = $this->crearEvento();

        $this->assertRechazado(
            fn () => $this->conexionDeAplicacion()
                ->table('audit_events')
                ->where('id', $evento)
                ->update(['action' => 'alterado']),
            '42501',
        );

        $this->assertSame(1, $this->contar($evento));
    }

    public function test_la_cuenta_de_aplicacion_no_puede_crear_objetos(): void
    {
        $this->assertRechazado(
            fn () => $this->conexionDeAplicacion()
                ->statement('CREATE TABLE tabla_creada_por_la_aplicacion (id integer)'),
            '42501',
        );

        $this->assertRechazado(
            fn () => $this->conexionDeAplicacion()
                ->statement('ALTER TABLE audit_events ADD COLUMN columna_agregada_por_la_aplicacion integer'),
            '42501',
        );
    }

    public function test_la_cuenta_de_aplicacion_no_es_superusuario_ni_miembro_de_la_de_retencion(): void
    {
        $aplicacion = $this->conexionDeAplicacion();

        $this->assertSame(
            'false',
            $this->texto($aplicacion->selectOne('SELECT rolsuper::text AS valor FROM pg_roles WHERE rolname = current_user')->valor),
        );

        $this->assertSame(
            'false',
            $this->texto($aplicacion->selectOne(
                'SELECT pg_has_role(current_user, ?, \'MEMBER\')::text AS valor',
                [(string) config('database.roles.retencion')],
            )->valor),
        );
    }

    public function test_la_cuenta_de_retencion_borra_solo_dentro_de_su_transaccion_autorizada(): void
    {
        $evento = $this->crearEvento();
        $retencion = $this->conexionDeRetencion();

        // Fuera de la transacción autorizada el trigger append-only la frena.
        $this->assertRechazado(
            fn () => $retencion->table('audit_events')->where('id', $evento)->delete(),
            'P0001',
        );

        $this->assertSame(1, $this->contar($evento));

        $retencion->transaction(function () use ($retencion, $evento): void {
            $retencion->statement("SET LOCAL audit.retention = 'on'");

            $this->assertSame(
                1,
                $retencion->table('audit_events')->where('id', $evento)->delete(),
            );
        });

        $this->assertSame(0, $this->contar($evento));
    }

    public function test_el_bypass_no_le_sirve_a_una_cuenta_con_todos_los_privilegios_sobre_la_tabla(): void
    {
        $evento = $this->crearEvento();

        // La cuenta de migraciones es dueña de la tabla: tiene todos los
        // privilegios y aun así el bypass no le alcanza, porque no es la
        // cuenta de retención.
        DB::statement('SAVEPOINT bypass_de_cuenta_privilegiada');

        try {
            DB::statement("SET LOCAL audit.retention = 'on'");
            DB::table('audit_events')->where('id', $evento)->delete();
            $this->fail('La cuenta de migraciones no debía poder borrar eventos de auditoría.');
        } catch (QueryException $excepcion) {
            $this->assertSame('P0001', (string) ($excepcion->errorInfo[0] ?? ''));
        } finally {
            DB::statement('ROLLBACK TO SAVEPOINT bypass_de_cuenta_privilegiada');
        }

        $this->assertSame(1, $this->contar($evento));
    }

    private function assertRechazado(callable $operacion, string $codigoEsperado): void
    {
        $conexion = $this->conexionDeAplicacion();

        try {
            $operacion();
            $this->fail("La operación debía ser rechazada con {$codigoEsperado}.");
        } catch (QueryException $excepcion) {
            $this->assertSame(
                $codigoEsperado,
                (string) ($excepcion->errorInfo[0] ?? ''),
                $excepcion->getMessage(),
            );
        } finally {
            if ($conexion->transactionLevel() > 0) {
                $conexion->rollBack();
            }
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

    private function contar(int $id): int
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

    private function texto(mixed $valor): string
    {
        return is_bool($valor) ? ($valor ? 'true' : 'false') : (string) $valor;
    }
}
