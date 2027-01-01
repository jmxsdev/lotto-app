<?php

namespace Tests\Feature;

use App\Models\Banca;
use App\Models\ContadorVenta;
use App\Models\Juego;
use App\Models\JuegoLimite;
use App\Models\TipoJuego;
use App\Models\User;
use App\Services\ContadorVentasService;
use App\Services\JuegoLimiteService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Schema de límites fail-closed por tipo de juego y creación/reversión
 * atómica de contadores de ventas (always-register, sin depender del límite).
 */
final class LimitesSchemaContadorTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    private function superUser(): User
    {
        $super = User::where('email', 'super@lotto.com')->firstOrFail();
        $super->assignRole('super_master');

        return $super;
    }

    /**
     * Creado DESPUÉS del seeding: TiposJuegoSeeder no le asigna `tipo_id`,
     * así que `tipoJuego` queda null (el escenario de juego sin tipo).
     */
    private function juegoSinTipo(): Juego
    {
        return Juego::create([
            'name' => 'Juego Sin Tipo '.uniqid(),
            'slug' => 'juego-sin-tipo-'.uniqid(),
            'type' => 'animalitos',
            'active' => true,
        ]);
    }

    private function bancaSeeded(): Banca
    {
        return Banca::where('code', 'BT001')->firstOrFail();
    }

    // ==================================================================
    // S4 backend — schema fail-closed para juegos sin tipo
    // ==================================================================

    public function test_batch_con_juego_sin_tipo_rechaza_clave_desconocida_con_422(): void
    {
        $banca = $this->bancaSeeded();
        $juego = $this->juegoSinTipo();

        $response = $this->actingAs($this->superUser(), 'sanctum')
            ->postJson('/api/v1/limites/batch', [
                'limites' => [
                    [
                        'juego_id' => $juego->id,
                        'entidad_tipo' => 'banca', 'entidad_id' => $banca->id,
                        'moneda' => 'bs',
                        'limite_maximo' => 500,
                        'clave_desconocida' => 1,
                    ],
                ],
            ]);

        $response->assertStatus(422);

        $this->assertDatabaseMissing('juego_limites', [
            'juego_id' => $juego->id,
            'entidad_tipo' => 'banca',
            'entidad_id' => $banca->id,
            'moneda' => 'bs',
        ]);
    }

    public function test_validador_de_claves_rechaza_clave_desconocida_en_juego_sin_tipo(): void
    {
        $juego = $this->juegoSinTipo();

        try {
            (new JuegoLimiteService)->validarClavesEsquema([
                'juego_id' => $juego->id,
                'moneda' => 'bs',
                'limite_maximo' => 100,
                'limite_inexistente' => 5,
            ]);
            $this->fail('Una clave desconocida en un juego sin tipo debe rechazarse con 422.');
        } catch (ValidationException $e) {
            $this->assertSame(422, $e->status);
        }
    }

    public function test_juego_sin_tipo_sigue_aceptando_columnas_basicas_e_ignora_fraccion(): void
    {
        $banca = $this->bancaSeeded();
        $juego = $this->juegoSinTipo();
        $resultados = [];

        (new JuegoLimiteService)->aplicarItemLimite([
            'juego_id' => $juego->id,
            'entidad_tipo' => 'banca', 'entidad_id' => $banca->id,
            'moneda' => 'bs',
            'limite_minimo' => 100,
            'fraccion' => true,
            'limite_tiempo' => 30,
        ], null, $resultados);

        $this->assertCount(1, $resultados);

        $limite = JuegoLimite::where([
            'juego_id' => $juego->id,
            'entidad_tipo' => 'banca',
            'entidad_id' => $banca->id,
            'moneda' => 'bs',
        ])->firstOrFail();

        $this->assertSame(100.0, (float) $limite->limite_minimo);
        $this->assertFalse((bool) $limite->fraccion);
        $this->assertSame(30, (int) $limite->limite_tiempo);
    }

    public function test_juego_con_tipo_mantiene_la_validacion_por_schema(): void
    {
        $tipo = TipoJuego::create([
            'codigo' => 'tipo-schema-'.uniqid(),
            'nombre' => 'Tipo Schema',
            'activo' => true,
            'limites_schema' => [
                ['key' => 'limite_minimo', 'label' => 'Mínimo', 'type' => 'decimal'],
                ['key' => 'limite_maximo', 'label' => 'Máximo', 'type' => 'decimal'],
            ],
        ]);

        $juego = Juego::create([
            'name' => 'Juego Con Tipo '.uniqid(),
            'slug' => 'juego-con-tipo-'.uniqid(),
            'type' => 'animalitos',
            'tipo_id' => $tipo->id,
            'active' => true,
        ]);

        $banca = $this->bancaSeeded();
        $resultados = [];

        // Clave declarada en el schema: se acepta.
        (new JuegoLimiteService)->aplicarItemLimite([
            'juego_id' => $juego->id,
            'entidad_tipo' => 'banca', 'entidad_id' => $banca->id,
            'moneda' => 'bs',
            'limite_maximo' => 100,
        ], null, $resultados);

        $this->assertCount(1, $resultados);

        // Clave fuera del schema: se rechaza igual que antes.
        try {
            (new JuegoLimiteService)->aplicarItemLimite([
                'juego_id' => $juego->id,
                'entidad_tipo' => 'banca', 'entidad_id' => $banca->id,
                'moneda' => 'bs',
                'limite_tiempo' => 10,
            ], null, $resultados);
            $this->fail('limite_tiempo fuera del schema debe rechazarse con 422.');
        } catch (ValidationException $e) {
            $this->assertSame(422, $e->status);
        }
    }

    // ==================================================================
    // S9 — creación atómica del primer contador
    // ==================================================================

    public function test_dos_ventas_concurrentes_del_primer_contador_no_fallan_y_dejan_un_contador(): void
    {
        $entidadId = 9_000_000 + random_int(1, 999_999);
        $juegoId = 9_100_000 + random_int(1, 999_999);
        $base = base_path();

        $dir = '/tmp/opencode/f3b-race-'.uniqid();
        if (! mkdir($dir, 0777, true) && ! is_dir($dir)) {
            $this->fail('No se pudo crear el directorio scratch del test de concurrencia.');
        }

        $race = null;

        try {
            $script = $dir.'/child.php';
            $go = $dir.'/go';

            file_put_contents($script, <<<'PHP'
<?php
[$script, $base, $tipo, $entidadId, $juegoId, $moneda, $monto, $maximo, $go] = $argv;
require $base.'/vendor/autoload.php';
$app = require $base.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$deadline = microtime(true) + 30;
while (! file_exists($go)) {
    if (microtime(true) > $deadline) {
        fwrite(STDOUT, "BARRIER_TIMEOUT\n");
        exit(2);
    }
    usleep(10000);
}

try {
    $servicio = $app->make(App\Services\ContadorVentasService::class);
    $resultado = $servicio->evaluarYRegistrar(
        $tipo, (int) $entidadId, (int) $juegoId, $moneda, (int) $monto, (int) $maximo,
    );
    fwrite(STDOUT, 'RESULT '.($resultado->esPermitido() ? 'permitido' : 'denegado')."\n");
} catch (Throwable $e) {
    fwrite(STDOUT, 'EXCEPTION '.$e->getMessage()."\n");
}
PHP);

            // La conexión mysql de Laravel hereda DB_* del entorno (hoy
            // PostgreSQL para la suite); la carrera usa su propio MySQL
            // local (contenedor de pruebas, configurable por TEST_MYSQL_*).
            $mysql = array_merge(config('database.connections.mysql'), [
                'host' => env('TEST_MYSQL_HOST', '127.0.0.1'),
                'port' => env('TEST_MYSQL_PORT', '3306'),
                'database' => env('TEST_MYSQL_DATABASE', 'lotto_kernel_test'),
                'username' => env('TEST_MYSQL_USERNAME', 'root'),
                'password' => env('TEST_MYSQL_PASSWORD', ''),
            ]);
            $envVars = sprintf(
                'APP_ENV=testing DB_CONNECTION=mysql DB_HOST=%s DB_PORT=%s DB_DATABASE=%s DB_USERNAME=%s DB_PASSWORD=%s',
                escapeshellarg((string) $mysql['host']),
                escapeshellarg((string) $mysql['port']),
                escapeshellarg((string) $mysql['database']),
                escapeshellarg((string) $mysql['username']),
                escapeshellarg((string) $mysql['password']),
            );
            $command = sprintf(
                'cd %s && %s php %s %s %s %d %d %s %d %d %s',
                escapeshellarg($base),
                $envVars,
                escapeshellarg($script),
                escapeshellarg($base),
                escapeshellarg('banca'),
                $entidadId,
                $juegoId,
                escapeshellarg('bs'),
                600,
                1_000,
                escapeshellarg($go),
            );

            $procesos = [];
            $pipes = [];
            for ($i = 0; $i < 4; $i++) {
                $procesos[$i] = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes[$i]);
            }

            // Barrera: los cuatro intentan crear el primer contador a la vez.
            touch($go);

            $textos = [];
            foreach ($procesos as $i => $proceso) {
                $stdout = stream_get_contents($pipes[$i][1]);
                $stderr = stream_get_contents($pipes[$i][2]);
                fclose($pipes[$i][1]);
                fclose($pipes[$i][2]);
                $codigo = proc_close($proceso);
                $textos[] = ['codigo' => $codigo, 'salida' => $stdout.$stderr];
            }

            foreach ($textos as $texto) {
                $this->assertStringNotContainsString(
                    'EXCEPTION',
                    $texto['salida'],
                    'Una venta concurrente falló: '.$texto['salida']
                );
                $this->assertStringContainsString('RESULT', $texto['salida']);
            }

            $permitidas = count(array_filter(
                $textos,
                static fn (array $t): bool => str_contains($t['salida'], 'RESULT permitido'),
            ));
            $this->assertSame(1, $permitidas, 'Exactamente una venta concurrente debe caber en el límite.');

            // Conexión fresca: ve los commits de los procesos hijos.
            config(['database.connections.race' => $mysql]);
            $race = DB::connection('race');

            $this->assertSame(
                1,
                (int) $race->table('contadores_ventas')->where('entidad_id', $entidadId)->count(),
                'Las ventas concurrentes deben dejar UNA sola fila de contador.',
            );
            $this->assertSame(
                600,
                (int) $race->table('contadores_ventas')->where('entidad_id', $entidadId)->value('acumulado_centavos'),
            );
        } finally {
            $race?->table('contadores_ventas')->where('entidad_id', $entidadId)->delete();

            foreach (glob($dir.'/*') ?: [] as $archivo) {
                @unlink($archivo);
            }
            @rmdir($dir);
        }
    }

    public function test_el_contador_creado_se_reutiliza_sin_duplicar(): void
    {
        $servicio = app(ContadorVentasService::class);
        $entidadId = 9_200_000 + random_int(1, 999_999);

        $primera = $servicio->evaluarYRegistrar('banca', $entidadId, 10, 'bs', 600, 1_000);
        $this->assertTrue($primera->esPermitido());

        $segunda = $servicio->evaluarYRegistrar('banca', $entidadId, 10, 'bs', 600, 1_000);
        $this->assertFalse($segunda->esPermitido());

        $this->assertSame(1, ContadorVenta::where('entidad_id', $entidadId)->count());
        $this->assertSame(600, (int) ContadorVenta::where('entidad_id', $entidadId)->value('acumulado_centavos'));
    }

    public function test_venta_sin_maximo_acumula_y_revertir_resta_simetrico(): void
    {
        $servicio = app(ContadorVentasService::class);
        $entidadId = 9_300_000 + random_int(1, 999_999);

        // Sin límite (máximo null): la venta se permite y se acumula igual.
        $permitida = $servicio->evaluarYRegistrar('banca', $entidadId, 10, 'bs', 700, null);
        $this->assertTrue($permitida->esPermitido());
        $this->assertSame(
            700,
            (int) ContadorVenta::where('entidad_id', $entidadId)->value('acumulado_centavos'),
        );

        $servicio->revertir('banca', $entidadId, 10, 'bs', 700);
        $this->assertSame(
            0,
            (int) ContadorVenta::where('entidad_id', $entidadId)->value('acumulado_centavos'),
        );
    }
}
