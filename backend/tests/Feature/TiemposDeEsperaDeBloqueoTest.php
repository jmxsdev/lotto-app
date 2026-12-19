<?php

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * En PostgreSQL un `SELECT ... FOR UPDATE` espera de forma indefinida por
 * defecto; en MySQL la espera estaba acotada por `innodb_lock_wait_timeout`.
 * La conexión de la aplicación lleva ahora `lock_timeout` y `statement_timeout`
 * (configurables por entorno), de modo que una transacción colgada falla en
 * lugar de agotar workers y conexiones.
 */
class TiemposDeEsperaDeBloqueoTest extends TestCase
{
    use RefreshDatabase;

    private const CONEXION_QUE_ESPERA = 'conexion_con_espera_acotada';

    private const CONEXION_QUE_BLOQUEA = 'conexion_que_sostiene_el_bloqueo';

    private const MILISEGUNDOS_DE_ESPERA = 400;

    private string $clave = '';

    protected function setUp(): void
    {
        parent::setUp();

        $this->clave = 'espera-de-bloqueo-'.Str::lower(Str::random(12));

        $this->registrarConexion(self::CONEXION_QUE_BLOQUEA, null);
        $this->registrarConexion(self::CONEXION_QUE_ESPERA, self::MILISEGUNDOS_DE_ESPERA);
    }

    protected function tearDown(): void
    {
        foreach ([self::CONEXION_QUE_BLOQUEA, self::CONEXION_QUE_ESPERA] as $nombre) {
            $conexion = DB::connection($nombre);

            while ($conexion->transactionLevel() > 0) {
                $conexion->rollBack();
            }
        }

        // La fila se confirmó por otra conexión: se borra por la misma vía, no
        // por la transacción del test (que se revierte y la dejaría viva).
        DB::connection(self::CONEXION_QUE_BLOQUEA)->table('configuraciones')->where('key', $this->clave)->delete();

        foreach ([self::CONEXION_QUE_BLOQUEA, self::CONEXION_QUE_ESPERA] as $nombre) {
            DB::purge($nombre);
        }

        parent::tearDown();
    }

    public function test_la_conexion_de_la_aplicacion_no_espera_bloqueos_ni_sentencias_indefinidamente(): void
    {
        $this->assertNotSame('0', $this->valorDeSesion('lock_timeout'), 'La espera de bloqueo debe estar acotada.');
        $this->assertNotSame('0', $this->valorDeSesion('statement_timeout'), 'La duración de sentencia debe estar acotada.');

        $this->assertSame(
            $this->milisegundosDe((string) config('database.connections.pgsql.server_options.lock_timeout')),
            $this->milisegundosDe($this->valorDeSesion('lock_timeout')),
            'La sesión debe reflejar el valor configurado.',
        );

        $this->assertGreaterThan(
            $this->milisegundosDe($this->valorDeSesion('lock_timeout')),
            $this->milisegundosDe($this->valorDeSesion('statement_timeout')),
            'statement_timeout debe quedar por encima de lock_timeout para que el error de bloqueo sea el que aflora.',
        );
    }

    public function test_un_bloqueo_largo_expira_en_lugar_de_esperar_indefinidamente(): void
    {
        $id = $this->crearFila();

        $bloquea = DB::connection(self::CONEXION_QUE_BLOQUEA);
        $bloquea->beginTransaction();
        $bloquea->table('configuraciones')->where('id', $id)->lockForUpdate()->first();

        $espera = DB::connection(self::CONEXION_QUE_ESPERA);
        $espera->beginTransaction();

        $inicio = microtime(true);
        $codigo = '';

        try {
            $espera->table('configuraciones')->where('id', $id)->lockForUpdate()->first();
        } catch (QueryException $excepcion) {
            $codigo = (string) ($excepcion->errorInfo[0] ?? '');
        }

        $duracion = microtime(true) - $inicio;
        $espera->rollBack();

        $this->assertSame('55P03', $codigo, 'La espera de bloqueo agotada se reconoce por el código de PostgreSQL.');
        $this->assertLessThan(5.0, $duracion, 'La espera debe agotarse en el tiempo configurado, no colgar la conexión.');

        // Al liberar el bloqueo, la misma fila vuelve a estar disponible.
        $bloquea->rollBack();

        $espera->beginTransaction();

        $this->assertNotNull(
            $espera->table('configuraciones')->where('id', $id)->lockForUpdate()->first(),
            'Con el bloqueo liberado la fila debe poder volver a bloquearse.',
        );

        $espera->rollBack();
    }

    private function valorDeSesion(string $nombre): string
    {
        return (string) DB::selectOne('SELECT current_setting(?) AS valor', [$nombre])->valor;
    }

    /**
     * Convierte a milisegundos los valores que acepta PostgreSQL para estos
     * parámetros (`50000`, `400ms`, `50s`, `1min`).
     */
    private function milisegundosDe(string $valor): int
    {
        if (preg_match('/^(\d+)(ms|s|min)?$/', trim($valor), $coincidencias) !== 1) {
            $this->fail("Valor de espera no reconocido: {$valor}");
        }

        $numero = (int) $coincidencias[1];

        return match ($coincidencias[2] ?? '') {
            's' => $numero * 1000,
            'min' => $numero * 60000,
            default => $numero,
        };
    }

    private function crearFila(): int
    {
        return (int) DB::connection(self::CONEXION_QUE_BLOQUEA)->table('configuraciones')->insertGetId([
            'key' => $this->clave,
            'value' => json_encode(['origen' => 'prueba-de-espera-de-bloqueo']),
        ]);
    }

    private function registrarConexion(string $nombre, ?int $esperaDeBloqueoEnMilisegundos): void
    {
        $base = (string) config('database.default');
        $config = config("database.connections.{$base}");

        if ($esperaDeBloqueoEnMilisegundos !== null) {
            $config['server_options'] = [
                'lock_timeout' => (string) $esperaDeBloqueoEnMilisegundos,
                'statement_timeout' => (string) ($esperaDeBloqueoEnMilisegundos * 10),
            ];
        }

        config(["database.connections.{$nombre}" => $config]);

        DB::purge($nombre);
    }
}
