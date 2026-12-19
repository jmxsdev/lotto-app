<?php

namespace Tests\Feature;

use App\Models\Banca;
use App\Models\CierreCaja;
use App\Models\ExchangeRate;
use App\Models\Grupo;
use App\Models\Master;
use App\Models\SuperMaster;
use App\Models\Taquilla;
use App\Models\User;
use App\Services\CierreService;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\ConexionesDeRoles;
use Tests\TestCase;

/**
 * Invariante de cadena de cierres bajo concurrencia real.
 *
 * Dos conexiones MySQL independientes sobre la misma base, con datos
 * confirmados (no la transacción del test): mientras la primera mantiene
 * abierta la transacción de un cierre manual —con la fila de la taquilla
 * bloqueada por `lockForUpdate`—, la segunda intenta cerrar el día
 * automático y espera ese bloqueo. Al confirmarse la primera, la segunda
 * encadena su período sobre el fin anterior: los períodos de la taquilla
 * nunca se solapan ni dejan huecos.
 *
 * Los fixtures se crean y se borran por su cuenta (viven fuera de la
 * transacción de `RefreshDatabase`), así que el test limpia todo lo que
 * confirma.
 */
class CadenaDeCierresConcurrenteTest extends TestCase
{
    use ConexionesDeRoles;
    use RefreshDatabase;

    private const CONEXION_MANUAL = 'cierre_cadena_manual';

    private const CONEXION_AUTOMATICO = 'cierre_cadena_automatico';

    private const SEGUNDOS_DE_ESPERA_DE_BLOQUEO = 2;

    private string $conexionOriginal = '';

    private string $token = '';

    private ?int $superMasterId = null;

    private ?int $masterId = null;

    private ?int $bancaId = null;

    private ?int $grupoId = null;

    private ?int $taquillaId = null;

    private ?int $usuarioId = null;

    private ?int $tasaId = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->conexionOriginal = (string) config('database.default');
        $this->token = Str::upper(Str::random(10));

        $this->registrarConexionesDeRoles();
        $this->registrarConexion(self::CONEXION_MANUAL);
        $this->registrarConexion(self::CONEXION_AUTOMATICO);
    }

    protected function tearDown(): void
    {
        $this->cerrarTransaccionesAbiertas();
        $this->borrarFixtures();

        config(['database.default' => $this->conexionOriginal]);

        DB::purge(self::CONEXION_MANUAL);
        DB::purge(self::CONEXION_AUTOMATICO);

        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_el_cierre_automatico_espera_el_bloqueo_del_cierre_manual_y_encadena_sin_solape(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 8, 11, 20, 0, 0));

        $this->crearFixtures();

        $servicio = $this->app->make(CierreService::class);
        $dia = Carbon::create(2026, 8, 11, 0, 0, 0);

        // La primera conexión abre la transacción del cierre manual y conserva
        // el bloqueo de la fila de la taquilla.
        $this->usarConexion(self::CONEXION_MANUAL);
        DB::connection(self::CONEXION_MANUAL)->beginTransaction();

        $manual = $servicio->crearCierre($this->taquillaId, $this->usuarioId);

        $this->assertSame(CierreCaja::ORIGEN_MANUAL, $manual['cierre']->origen);

        // La segunda conexión intenta cerrar el día automático mientras la
        // primera sigue abierta: debe esperar el bloqueo y agotar la espera.
        $this->usarConexion(self::CONEXION_AUTOMATICO);
        $this->limitarEsperaDeBloqueo(self::CONEXION_AUTOMATICO);

        $bloqueado = false;

        try {
            $servicio->cerrarDiaAutomatico(Taquilla::findOrFail($this->taquillaId), $dia);
        } catch (QueryException $excepcion) {
            $bloqueado = $this->esEsperaDeBloqueoAgotada($excepcion);
        }

        $this->assertTrue(
            $bloqueado,
            'El cierre automático debe esperar el bloqueo de la fila de la taquilla tomado por el cierre manual.'
        );

        // Confirmada la primera transacción, la segunda ya puede leer la
        // cadena: el intento bloqueado no dejó ninguna fila.
        $this->usarConexion(self::CONEXION_MANUAL);
        DB::connection(self::CONEXION_MANUAL)->commit();

        $this->assertSame(1, $this->filasDeLaTaquilla()->count());

        DB::purge(self::CONEXION_AUTOMATICO);
        $this->usarConexion(self::CONEXION_AUTOMATICO);

        $resultado = $servicio->cerrarDiaAutomatico(Taquilla::findOrFail($this->taquillaId), $dia);

        $this->assertSame('creado', $resultado['estado']);

        $filas = $this->filasDeLaTaquilla();

        $this->assertCount(2, $filas);

        $filaManual = $filas->firstWhere('origen', CierreCaja::ORIGEN_MANUAL);
        $filaAutomatica = $filas->firstWhere('origen', CierreCaja::ORIGEN_AUTOMATICO);

        $this->assertNotNull($filaManual);
        $this->assertNotNull($filaAutomatica);

        $this->assertSame('2026-08-11 20:00:00', $filaManual->fecha_fin->format('Y-m-d H:i:s'));
        $this->assertSame(
            $filaManual->fecha_fin->format('Y-m-d H:i:s'),
            $filaAutomatica->fecha_inicio->format('Y-m-d H:i:s'),
        );
        $this->assertSame('2026-08-11 23:59:59', $filaAutomatica->fecha_fin->format('Y-m-d H:i:s'));
        $this->assertSame('2026-08-11', $filaAutomatica->dia_cierre->format('Y-m-d'));
        $this->assertNull($filaAutomatica->created_by);

        $this->assertSinSolapesNiHuecos($filas);
    }

    /**
     * Períodos encadenados: cada inicio continúa exactamente el fin anterior
     * (sin solapes ni huecos) en la misma taquilla.
     *
     * @param  Collection<int, CierreCaja>  $filas
     */
    private function assertSinSolapesNiHuecos($filas): void
    {
        $ordenadas = $filas->sortBy([['fecha_fin', 'asc'], ['id', 'asc']])->values();

        for ($indice = 1; $indice < $ordenadas->count(); $indice++) {
            $anterior = $ordenadas[$indice - 1];
            $actual = $ordenadas[$indice];

            $this->assertEquals(
                $anterior->fecha_fin,
                $actual->fecha_inicio,
                'Cada cierre debe empezar donde terminó el anterior: sin solapes ni huecos.'
            );
        }
    }

    public function test_el_cierre_manual_espera_el_bloqueo_del_cierre_automatico_y_encadena_sin_solape(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 8, 12, 0, 5, 0));

        $this->crearFixtures();

        $servicio = $this->app->make(CierreService::class);
        $dia = Carbon::create(2026, 8, 11, 0, 0, 0);

        // La primera conexión abre la transacción del cierre automático del
        // día y conserva el bloqueo de la fila de la taquilla.
        $this->usarConexion(self::CONEXION_AUTOMATICO);
        DB::connection(self::CONEXION_AUTOMATICO)->beginTransaction();

        $resultado = $servicio->cerrarDiaAutomatico(Taquilla::findOrFail($this->taquillaId), $dia);

        $this->assertSame('creado', $resultado['estado']);

        // La segunda conexión intenta un cierre manual mientras la primera
        // sigue abierta: debe esperar el bloqueo y agotar la espera.
        $this->usarConexion(self::CONEXION_MANUAL);
        $this->limitarEsperaDeBloqueo(self::CONEXION_MANUAL);

        $bloqueado = false;

        try {
            $servicio->crearCierre($this->taquillaId, $this->usuarioId);
        } catch (QueryException $excepcion) {
            $bloqueado = $this->esEsperaDeBloqueoAgotada($excepcion);
        }

        $this->assertTrue(
            $bloqueado,
            'El cierre manual debe esperar el bloqueo de la fila de la taquilla tomado por el cierre automático.'
        );

        $this->usarConexion(self::CONEXION_AUTOMATICO);
        DB::connection(self::CONEXION_AUTOMATICO)->commit();

        $this->assertSame(1, $this->filasDeLaTaquilla()->count());

        DB::purge(self::CONEXION_MANUAL);
        $this->usarConexion(self::CONEXION_MANUAL);

        $manual = $servicio->crearCierre($this->taquillaId, $this->usuarioId);

        $this->assertFalse($manual['reclosed']);

        $filas = $this->filasDeLaTaquilla();

        $this->assertCount(2, $filas);

        $filaAutomatica = $filas->firstWhere('origen', CierreCaja::ORIGEN_AUTOMATICO);
        $filaManual = $filas->firstWhere('origen', CierreCaja::ORIGEN_MANUAL);

        $this->assertNotNull($filaAutomatica);
        $this->assertNotNull($filaManual);

        $this->assertSame('2026-08-11 23:59:59', $filaAutomatica->fecha_fin->format('Y-m-d H:i:s'));
        $this->assertSame(
            $filaAutomatica->fecha_fin->format('Y-m-d H:i:s'),
            $filaManual->fecha_inicio->format('Y-m-d H:i:s'),
        );
        $this->assertSame('2026-08-12 00:05:00', $filaManual->fecha_fin->format('Y-m-d H:i:s'));

        $this->assertSinSolapesNiHuecos($filas);
    }

    /**
     * @return Collection<int, CierreCaja>
     */
    private function filasDeLaTaquilla()
    {
        return CierreCaja::where('taquilla_id', $this->taquillaId)
            ->orderBy('fecha_inicio')
            ->orderBy('id')
            ->get();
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
        $this->usarConexion(self::CONEXION_MANUAL);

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

        $grupo = Grupo::create([
            'name' => 'Grupo '.$this->token,
            'code' => 'G'.$this->token,
            'banca_id' => $banca->id,
            'active' => true,
        ]);

        $usuario = User::create([
            'name' => 'Operadora '.$this->token,
            'email' => strtolower($this->token).'@cadena-concurrente.test',
            'password' => 'secreto-de-prueba',
            'active' => true,
        ]);

        $taquilla = Taquilla::create([
            'name' => 'Taquilla '.$this->token,
            'code' => 'T'.$this->token,
            'grupo_id' => $grupo->id,
            'activation_code' => 'AC'.$this->token,
            'active' => true,
            'created_by' => $usuario->id,
        ]);

        $tasa = ExchangeRate::create([
            'rate' => 36.50,
            'base_currency' => 'USD',
            'reference_date' => Carbon::create(2026, 8, 11, 9, 0, 0),
            'set_by' => $usuario->id,
            'notes' => 'Tasa de prueba de concurrencia',
            'is_active' => true,
        ]);

        $this->superMasterId = (int) $super->id;
        $this->masterId = (int) $master->id;
        $this->bancaId = (int) $banca->id;
        $this->grupoId = (int) $grupo->id;
        $this->taquillaId = (int) $taquilla->id;
        $this->usuarioId = (int) $usuario->id;
        $this->tasaId = (int) $tasa->id;
    }

    private function cerrarTransaccionesAbiertas(): void
    {
        foreach ([self::CONEXION_MANUAL, self::CONEXION_AUTOMATICO] as $nombre) {
            $conexion = DB::connection($nombre);

            while ($conexion->transactionLevel() > 0) {
                $conexion->rollBack();
            }
        }
    }

    private function borrarFixtures(): void
    {
        if ($this->taquillaId === null) {
            return;
        }

        $conexion = DB::connection(self::CONEXION_MANUAL);
        $cierres = $conexion->table('cierres_caja')->where('taquilla_id', $this->taquillaId)->pluck('id');

        // Los eventos de auditoría solo puede borrarlos la cuenta de
        // retención, dentro de su transacción autorizada.
        $retencion = $this->conexionDeRetencion();

        $retencion->transaction(function () use ($retencion, $cierres): void {
            $retencion->statement("SET LOCAL audit.retention = 'on'");
            $retencion->table('audit_events')->where('taquilla_id', $this->taquillaId)->delete();

            if ($cierres->isNotEmpty()) {
                $retencion->table('audit_events')
                    ->where('entity_type', 'cierre_caja')
                    ->whereIn('entity_id', $cierres->all())
                    ->delete();
            }
        });

        $conexion->table('cierres_caja')->where('taquilla_id', $this->taquillaId)->delete();
        $conexion->table('taquillas')->where('id', $this->taquillaId)->delete();
        $conexion->table('grupos')->where('id', $this->grupoId)->delete();
        $conexion->table('bancas')->where('id', $this->bancaId)->delete();
        $conexion->table('masters')->where('id', $this->masterId)->delete();
        $conexion->table('super_masters')->where('id', $this->superMasterId)->delete();
        $conexion->table('exchange_rates')->where('id', $this->tasaId)->delete();
        $conexion->table('users')->where('id', $this->usuarioId)->delete();

        $this->taquillaId = null;
    }

    /**
     * Espera máxima de bloqueo de la conexión: la segunda conexión debe
     * agotarla mientras la primera conserva el lock de la fila.
     */
    private function limitarEsperaDeBloqueo(string $conexion): void
    {
        $instancia = DB::connection($conexion);

        if ($instancia->getDriverName() === 'pgsql') {
            $instancia->statement("SET lock_timeout = '".self::SEGUNDOS_DE_ESPERA_DE_BLOQUEO."s'");

            return;
        }

        $instancia->statement('SET SESSION innodb_lock_wait_timeout = '.self::SEGUNDOS_DE_ESPERA_DE_BLOQUEO);
    }

    /**
     * ¿La excepción es el agotamiento de la espera de bloqueo?
     *
     * Se reconoce por el código del motor (PostgreSQL `55P03`, MySQL `1205`)
     * y no por el texto del error.
     */
    private function esEsperaDeBloqueoAgotada(QueryException $excepcion): bool
    {
        $codigo = (string) ($excepcion->errorInfo[0] ?? '');
        $codigoNumerico = (int) ($excepcion->errorInfo[1] ?? 0);

        return $codigo === '55P03' || $codigoNumerico === 1205;
    }
}
