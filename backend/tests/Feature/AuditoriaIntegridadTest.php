<?php

namespace Tests\Feature;

use App\Exceptions\AuditAppendOnlyException;
use App\Models\Juego;
use App\Models\JuegoAuditoria;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\CatalogoDeEsquema;
use Tests\Concerns\ConexionesDeRoles;
use Tests\TestCase;

/**
 * Integridad a nivel de base de datos.
 *
 * Las guardas append-only rechazan el UPDATE/DELETE directo, la purga de
 * retención es la única vía de borrado y solo desde su cuenta, las FK de
 * evidencia usan `SET NULL` y el modelo legacy `juego_auditoria` es de solo
 * lectura.
 */
class AuditoriaIntegridadTest extends TestCase
{
    use CatalogoDeEsquema;
    use ConexionesDeRoles;
    use RefreshDatabase;

    /** @var array<int, int> */
    private array $eventosConfirmados = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->registrarConexionesDeRoles();

        $this->seed(DatabaseSeeder::class);
    }

    protected function tearDown(): void
    {
        $this->borrarEventosConfirmados();
        $this->olvidarConexionesDeRoles();

        parent::tearDown();
    }

    public function test_update_directo_en_audit_events_es_rechazado(): void
    {
        $id = $this->createAuditEvent();

        $this->rechazarEscritura(
            fn () => DB::table('audit_events')->where('id', $id)->update(['action' => 'game.toggled']),
            'rechazo_de_actualizacion',
        );

        $this->assertSame('game.updated', DB::table('audit_events')->where('id', $id)->value('action'));
    }

    public function test_delete_directo_en_audit_events_es_rechazado(): void
    {
        $id = $this->createAuditEvent();

        $this->rechazarEscritura(
            fn () => DB::table('audit_events')->where('id', $id)->delete(),
            'rechazo_de_borrado',
        );

        $this->assertDatabaseHas('audit_events', ['id' => $id]);
    }

    /**
     * Ejecuta la escritura que la guarda debe rechazar y deja la transacción
     * utilizable: en PostgreSQL el rechazo aborta la transacción en curso y
     * las aserciones posteriores necesitan volver a un punto de control.
     */
    private function rechazarEscritura(callable $escritura, string $puntoDeControl): void
    {
        DB::statement("SAVEPOINT {$puntoDeControl}");

        try {
            $escritura();
            $this->fail('El trigger debe rechazar la escritura directa.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('append-only', $exception->getMessage());

            DB::statement("ROLLBACK TO SAVEPOINT {$puntoDeControl}");
        }
    }

    public function test_delete_es_permitido_solo_desde_la_cuenta_de_retencion(): void
    {
        // El evento se confirma por la cuenta de aplicación: la de retención
        // es otra sesión y solo ve lo confirmado.
        $id = $this->crearEventoConfirmado();

        $retencion = $this->conexionDeRetencion();

        $borrados = $retencion->transaction(function () use ($retencion, $id): int {
            $retencion->statement("SET LOCAL audit.retention = 'on'");

            return $retencion->table('audit_events')->where('id', $id)->delete();
        });

        $this->assertSame(1, $borrados);
        $this->assertDatabaseMissing('audit_events', ['id' => $id]);
    }

    public function test_las_fks_de_evidencia_usan_set_null(): void
    {
        $rules = $this->foreignKeyRules();

        $this->assertSame('SET NULL', $rules['pagos.created_by'] ?? null);
        $this->assertSame('SET NULL', $rules['cierres_caja.created_by'] ?? null);
        $this->assertSame('SET NULL', $rules['juego_auditoria.user_id'] ?? null);
        $this->assertSame('SET NULL', $rules['juego_auditoria.juego_id'] ?? null);
    }

    public function test_juego_auditoria_es_read_only(): void
    {
        $user = User::where('email', 'super@lotto.com')->firstOrFail();
        $juego = Juego::where('slug', 'triple-zulia')->firstOrFail();

        $id = DB::table('juego_auditoria')->insertGetId([
            'juego_id' => $juego->id,
            'user_id' => $user->id,
            'accion' => 'actualizar',
            'cambios' => json_encode(['before' => ['name' => 'A'], 'after' => ['name' => 'B']]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $model = JuegoAuditoria::findOrFail($id);

        $this->assertReadOnly(fn () => JuegoAuditoria::create([
            'juego_id' => $juego->id,
            'user_id' => $user->id,
            'accion' => 'actualizar',
            'cambios' => ['before' => [], 'after' => []],
        ]));

        $this->assertReadOnly(fn () => $model->update(['accion' => 'premios']));
        $this->assertReadOnly(fn () => $model->delete());

        $this->assertDatabaseHas('juego_auditoria', ['id' => $id, 'accion' => 'actualizar']);
    }

    private function createAuditEvent(): int
    {
        return (int) DB::table('audit_events')->insertGetId([
            'event_uuid' => (string) Str::uuid(),
            'schema_version' => 1,
            'occurred_at' => now()->utc()->format('Y-m-d H:i:s'),
            'actor_type' => 'system',
            'action' => 'game.updated',
            'entity_type' => 'juego',
            'entity_id' => 1,
        ]);
    }

    private function crearEventoConfirmado(): int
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

        $this->eventosConfirmados[] = $id;

        return $id;
    }

    private function borrarEventosConfirmados(): void
    {
        if ($this->eventosConfirmados === []) {
            return;
        }

        $retencion = $this->conexionDeRetencion();

        $retencion->transaction(function () use ($retencion): void {
            $retencion->statement("SET LOCAL audit.retention = 'on'");
            $retencion->table('audit_events')->whereIn('id', $this->eventosConfirmados)->delete();
        });

        $this->eventosConfirmados = [];
    }

    /**
     * @return array<string, string>
     */
    private function foreignKeyRules(): array
    {
        $rows = DB::select(<<<'SQL'
            SELECT kcu.table_name AS table_name,
                   kcu.column_name AS column_name,
                   rc.delete_rule AS delete_rule
            FROM information_schema.referential_constraints rc
            INNER JOIN information_schema.key_column_usage kcu
                ON kcu.constraint_name = rc.constraint_name
               AND kcu.constraint_schema = rc.constraint_schema
            WHERE rc.constraint_schema = ?
              AND (
                  (kcu.table_name = 'pagos' AND kcu.column_name = 'created_by')
                  OR (kcu.table_name = 'cierres_caja' AND kcu.column_name = 'created_by')
                  OR (kcu.table_name = 'juego_auditoria' AND kcu.column_name IN ('user_id', 'juego_id'))
              )
            SQL, [$this->esquemaActual()]);

        $rules = [];

        foreach ($rows as $row) {
            $rules[$row->table_name.'.'.$row->column_name] = $row->delete_rule;
        }

        return $rules;
    }

    private function assertReadOnly(callable $callback): void
    {
        try {
            $callback();
            $this->fail('JuegoAuditoria debe rechazar la escritura.');
        } catch (AuditAppendOnlyException $exception) {
            $this->assertStringContainsString('read-only', $exception->getMessage());
        }
    }
}
