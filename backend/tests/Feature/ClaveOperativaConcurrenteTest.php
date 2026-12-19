<?php

namespace Tests\Feature;

use App\Models\Banca;
use App\Models\ClaveOperativa;
use App\Models\Master;
use App\Models\SuperMaster;
use App\Models\User;
use App\Services\ClaveOperativaService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Lotto\Kernel\ClaveOperativa\Domain\TipoClave;
use Lotto\Kernel\Participaciones\Domain\EntidadRef;
use RuntimeException;
use Tests\TestCase;

/**
 * El contador de intentos fallidos de la clave operativa bajo concurrencia
 * real, en Read Committed.
 *
 * Dos sesiones distintas validan contra la misma entidad y el mismo actor: la
 * segunda espera el lock de la fila de intentos que sostiene la primera y,
 * cuando esa transacción confirma, el contador refleja los dos intentos. La
 * prueba afirma el bloqueo observable (la espera agotada con el código de
 * PostgreSQL) y la consistencia del contador, no la premisa de un snapshot.
 */
final class ClaveOperativaConcurrenteTest extends TestCase
{
    use RefreshDatabase;

    private const CONEXION_PRIMERA = 'clave_operativa_primera_sesion';

    private const CONEXION_SEGUNDA = 'clave_operativa_segunda_sesion';

    private const MILISEGUNDOS_DE_ESPERA = 400;

    private string $token = '';

    private string $conexionOriginal = '';

    private ?int $bancaId = null;

    private ?int $usuarioId = null;

    private ?int $superMasterId = null;

    private ?int $masterId = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->conexionOriginal = (string) config('database.default');
        $this->token = Str::upper(Str::random(10));

        $this->registrarConexion(self::CONEXION_PRIMERA);
        $this->registrarConexion(self::CONEXION_SEGUNDA);
    }

    protected function tearDown(): void
    {
        foreach ([self::CONEXION_PRIMERA, self::CONEXION_SEGUNDA] as $nombre) {
            $conexion = DB::connection($nombre);

            while ($conexion->transactionLevel() > 0) {
                $conexion->rollBack();
            }

            DB::purge($nombre);
        }

        config(['database.default' => $this->conexionOriginal]);

        $this->borrarFixtures();

        parent::tearDown();
    }

    public function test_la_segunda_sesion_espera_el_lock_de_intentos_y_el_contador_no_pierde_intentos(): void
    {
        $this->crearFixtures();

        $servicio = $this->app->make(ClaveOperativaService::class);
        $entidad = new EntidadRef('banca', (int) $this->bancaId);

        // La primera sesión valida mal y conserva el lock de la fila de
        // intentos hasta confirmar su transacción.
        $this->usarConexion(self::CONEXION_PRIMERA);
        $primera = DB::connection(self::CONEXION_PRIMERA);
        $primera->beginTransaction();

        $this->intentarValidar($servicio, $entidad);

        // La segunda sesión intenta lo mismo sobre la misma fila: espera.
        $this->usarConexion(self::CONEXION_SEGUNDA);
        $segunda = DB::connection(self::CONEXION_SEGUNDA);
        $segunda->statement("SET lock_timeout = '".self::MILISEGUNDOS_DE_ESPERA."ms'");

        $codigo = $this->codigoDeFallo(fn () => $this->intentarValidar($servicio, $entidad));

        $this->assertSame('55P03', $codigo, 'La segunda sesión debe agotar la espera del lock de la fila de intentos.');

        // Confirmada la primera, la segunda reintenta: el contador refleja
        // los dos intentos fallidos.
        $this->usarConexion(self::CONEXION_PRIMERA);
        $primera->commit();

        $this->usarConexion(self::CONEXION_SEGUNDA);
        DB::purge(self::CONEXION_SEGUNDA);
        $this->usarConexion(self::CONEXION_SEGUNDA);

        $this->intentarValidar($servicio, $entidad);

        $this->assertSame(
            2,
            (int) DB::connection(self::CONEXION_SEGUNDA)
                ->table('intentos_clave_operativa')
                ->where('user_id', $this->usuarioId)
                ->where('entidad_tipo', 'banca')
                ->where('entidad_id', $this->bancaId)
                ->value('intentos_fallidos'),
            'Cada validación fallida debe quedar contada.',
        );
    }

    private function intentarValidar(ClaveOperativaService $servicio, EntidadRef $entidad): void
    {
        try {
            $servicio->validar($entidad, TipoClave::CierreCaja, '9999', User::findOrFail($this->usuarioId));
        } catch (QueryException $excepcion) {
            // La espera de bloqueo agotada es parte de lo que se afirma.
            throw $excepcion;
        } catch (RuntimeException) {
            // Clave incorrecta: es el resultado esperado de la validación.
        }
    }

    private function codigoDeFallo(callable $operacion): string
    {
        try {
            $operacion();
        } catch (QueryException $excepcion) {
            return (string) ($excepcion->errorInfo[0] ?? '');
        }

        return '';
    }

    private function registrarConexion(string $nombre): void
    {
        $base = (string) config('database.default');

        config(["database.connections.{$nombre}" => config("database.connections.{$base}")]);

        DB::purge($nombre);
    }

    private function usarConexion(string $nombre): void
    {
        config(['database.default' => $nombre]);
    }

    private function crearFixtures(): void
    {
        $this->usarConexion(self::CONEXION_PRIMERA);

        $super = SuperMaster::create([
            'name' => 'Super '.$this->token,
            'code' => 'S'.$this->token,
            'active' => true,
        ]);

        $master = Master::create([
            'super_master_id' => $super->id,
            'name' => 'Master '.$this->token,
            'code' => 'M'.$this->token,
            'active' => true,
        ]);

        $banca = Banca::create([
            'name' => 'Banca '.$this->token,
            'code' => 'B'.$this->token,
            'active' => true,
            'master_id' => $master->id,
        ]);

        $usuario = User::create([
            'name' => 'Operadora '.$this->token,
            'email' => strtolower($this->token).'@clave-operativa-concurrente.test',
            'password' => 'secreto-de-prueba',
            'active' => true,
        ]);

        ClaveOperativa::create([
            'entidad_tipo' => 'banca',
            'entidad_id' => $banca->id,
            'tipo' => TipoClave::CierreCaja->value,
            'hash' => Hash::make('1234'),
            'activa' => true,
            'created_by' => $usuario->id,
            'updated_by' => $usuario->id,
        ]);

        $this->superMasterId = (int) $super->id;
        $this->masterId = (int) $master->id;
        $this->bancaId = (int) $banca->id;
        $this->usuarioId = (int) $usuario->id;
    }

    private function borrarFixtures(): void
    {
        if ($this->bancaId === null) {
            return;
        }

        $conexion = DB::connection(self::CONEXION_PRIMERA);

        $conexion->table('intentos_clave_operativa')->where('user_id', $this->usuarioId)->delete();
        $conexion->table('claves_operativas')->where('entidad_tipo', 'banca')->where('entidad_id', $this->bancaId)->delete();
        $conexion->table('bancas')->where('id', $this->bancaId)->delete();
        $conexion->table('masters')->where('id', $this->masterId)->delete();
        $conexion->table('super_masters')->where('id', $this->superMasterId)->delete();
        $conexion->table('users')->where('id', $this->usuarioId)->delete();

        $this->bancaId = null;
    }
}
