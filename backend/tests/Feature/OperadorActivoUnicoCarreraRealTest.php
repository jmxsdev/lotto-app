<?php

namespace Tests\Feature;

use App\Models\Banca;
use App\Models\Master;
use App\Models\Operador;
use App\Models\SuperMaster;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Lotto\Kernel\Identidad\Domain\Excepcion\EntidadYaTieneOperadorActivo;
use Tests\TestCase;

/**
 * La carrera real de dos activaciones simultáneas sobre la misma entidad.
 *
 * Dos transacciones reales, en Read Committed: la segunda espera el índice
 * único parcial que sostiene la primera y, cuando esa confirma, la base
 * rechaza el segundo operador activo. Se afirma el bloqueo observable (la
 * espera agotada) y el rechazo (la violación del índice), no una simulación
 * dentro de la misma conexión.
 */
final class OperadorActivoUnicoCarreraRealTest extends TestCase
{
    use RefreshDatabase;

    private const CONEXION_PRIMERA = 'operador_carrera_primera_transaccion';

    private const CONEXION_SEGUNDA = 'operador_carrera_segunda_transaccion';

    private const MILISEGUNDOS_DE_ESPERA = 400;

    private string $token = '';

    private string $conexionOriginal = '';

    private ?int $bancaId = null;

    private ?int $masterId = null;

    private ?int $superMasterId = null;

    /** @var array<int, int> */
    private array $usuariosCreados = [];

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

    public function test_dos_transacciones_reales_no_dejan_dos_operadores_activos(): void
    {
        $this->crearFixtures();

        $incumbenteUsuario = $this->usuariosCreados[0];
        $segundoUsuario = $this->usuariosCreados[1];

        // La primera transacción activa al operador y conserva el índice.
        $this->usarConexion(self::CONEXION_PRIMERA);
        $primera = DB::connection(self::CONEXION_PRIMERA);
        $primera->beginTransaction();

        Operador::create([
            'user_id' => $incumbenteUsuario,
            'entidad_tipo' => 'banca',
            'entidad_id' => $this->bancaId,
            'active' => true,
        ]);

        // La segunda transacción intenta activar otro sobre la misma entidad:
        // su chequeo previo no ve la fila sin confirmar y la escritura espera.
        $this->usarConexion(self::CONEXION_SEGUNDA);
        $segunda = DB::connection(self::CONEXION_SEGUNDA);
        $segunda->statement("SET lock_timeout = '".self::MILISEGUNDOS_DE_ESPERA."ms'");
        $segunda->beginTransaction();

        $codigo = $this->codigoDeFallo(fn () => Operador::create([
            'user_id' => $segundoUsuario,
            'entidad_tipo' => 'banca',
            'entidad_id' => $this->bancaId,
            'active' => true,
        ]));

        $this->assertSame('55P03', $codigo, 'La segunda activación debe esperar el índice único de la primera.');

        $segunda->rollBack();

        // Confirmada la primera, la segunda vuelve a intentarlo.
        $this->usarConexion(self::CONEXION_PRIMERA);
        $primera->commit();

        $this->usarConexion(self::CONEXION_SEGUNDA);

        try {
            Operador::create([
                'user_id' => $segundoUsuario,
                'entidad_tipo' => 'banca',
                'entidad_id' => $this->bancaId,
                'active' => true,
            ]);
            $this->fail('La segunda activación debía rechazarse.');
        } catch (EntidadYaTieneOperadorActivo $excepcion) {
            $this->assertSame('banca', $excepcion->entidadTipo());
            $this->assertSame((int) $this->bancaId, $excepcion->entidadId());
        }

        // Y el índice parcial sigue siendo la última guarda para quien
        // escribe sin pasar por el modelo.
        $codigo = $this->codigoDeFallo(fn () => DB::connection(self::CONEXION_SEGUNDA)->table('operadores')->insert([
            'user_id' => $segundoUsuario,
            'entidad_tipo' => 'banca',
            'entidad_id' => $this->bancaId,
            'active' => true,
        ]));

        $this->assertSame('23505', $codigo, 'El índice único parcial debe rechazar el segundo operador activo.');

        $this->assertSame(1, $this->activosDe());
        $this->assertSame(0, DB::connection(self::CONEXION_SEGUNDA)->table('operadores')->where('user_id', $segundoUsuario)->count());
    }

    private function activosDe(): int
    {
        return DB::connection(self::CONEXION_PRIMERA)
            ->table('operadores')
            ->where('entidad_tipo', 'banca')
            ->where('entidad_id', $this->bancaId)
            ->where('active', true)
            ->count();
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

        foreach (['incumbente', 'segundo'] as $rol) {
            $usuario = User::create([
                'name' => 'Operadora '.$rol.' '.$this->token,
                'email' => strtolower($rol.'-'.$this->token).'@operador-carrera.test',
                'password' => 'secreto-de-prueba',
                'active' => true,
            ]);

            $this->usuariosCreados[] = (int) $usuario->id;
        }

        $this->superMasterId = (int) $super->id;
        $this->masterId = (int) $master->id;
        $this->bancaId = (int) $banca->id;
    }

    private function borrarFixtures(): void
    {
        if ($this->bancaId === null) {
            return;
        }

        $conexion = DB::connection(self::CONEXION_PRIMERA);

        $conexion->table('operadores')->where('entidad_tipo', 'banca')->where('entidad_id', $this->bancaId)->delete();
        $conexion->table('bancas')->where('id', $this->bancaId)->delete();
        $conexion->table('masters')->where('id', $this->masterId)->delete();
        $conexion->table('super_masters')->where('id', $this->superMasterId)->delete();
        $conexion->table('users')->whereIn('id', $this->usuariosCreados)->delete();

        $this->bancaId = null;
        $this->usuariosCreados = [];
    }
}
