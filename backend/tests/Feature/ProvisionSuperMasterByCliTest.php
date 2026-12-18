<?php

namespace Tests\Feature;

use App\Audit\AuditRecorder;
use App\Exceptions\AuditWriteException;
use App\Models\AuditEvent;
use App\Models\Operador;
use App\Models\SuperMaster;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\PresenceVerifierInterface;
use Mockery\MockInterface;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Alta de super_master por CLI.
 *
 * Una invocación crea usuario + entidad + operador activo + auditoría en una
 * sola transacción; cualquier rechazo deja las cuatro tablas sin cambios y
 * nunca deja escapar un error crudo de base de datos.
 */
class ProvisionSuperMasterByCliTest extends TestCase
{
    use RefreshDatabase;

    private const CREDENCIAL_INICIAL = 'Credencial-Inicial-Solo-Tests';

    private const CREDENCIAL_ROTADA = 'Credencial-Rotada-Solo-Tests';

    protected function setUp(): void
    {
        parent::setUp();

        config(['audit.enabled' => true, 'audit.hash_chain' => false]);

        $this->seed(RolesAndPermissionsSeeder::class);

        $this->definirCredencialInicial(self::CREDENCIAL_INICIAL);
    }

    protected function tearDown(): void
    {
        $this->definirCredencialInicial(null);

        parent::tearDown();
    }

    public function test_crea_usuario_entidad_operador_y_auditoria_en_una_sola_transaccion(): void
    {
        $exit = $this->provisionar($this->opcionesValidas());

        $this->assertSame(0, $exit);

        $salida = Artisan::output();

        $this->assertStringContainsString('super-uno@lotto.test', $salida);
        $this->assertStringNotContainsString(self::CREDENCIAL_INICIAL, $salida);

        $usuario = User::query()->where('email', 'super-uno@lotto.test')->firstOrFail();

        $this->assertSame('Super Uno', $usuario->name);
        $this->assertTrue($usuario->hasRole('super_master'));
        $this->assertTrue($usuario->active);
        $this->assertTrue(Hash::check(self::CREDENCIAL_INICIAL, (string) $usuario->password));

        $entidad = SuperMaster::query()->where('code', 'SM-'.$usuario->id)->firstOrFail();

        $this->assertSame('Super Uno', $entidad->name);
        $this->assertNull($entidad->created_by);
        $this->assertTrue($entidad->active);

        $operadores = Operador::query()
            ->where('entidad_tipo', 'super_master')
            ->where('entidad_id', $entidad->id)
            ->get();

        $this->assertCount(1, $operadores);
        $this->assertSame($usuario->id, (int) $operadores->first()->user_id);
        $this->assertTrue($operadores->first()->active);

        $eventos = DB::table('audit_events')->where('action', 'user.created')->get();

        $this->assertCount(1, $eventos);

        $evento = $eventos->first();

        $this->assertSame('system', $evento->actor_type);
        $this->assertNull($evento->actor_id);
        $this->assertSame('command:super-master:provision', $evento->actor_label);
        $this->assertSame('user', $evento->entity_type);
        $this->assertSame($usuario->id, (int) $evento->entity_id);
        $this->assertSame('Alta inicial por provisioning', $evento->reason_text);
        $this->assertNull($evento->banca_id);
        $this->assertNull($evento->grupo_id);
        $this->assertNull($evento->agencia_id);
        $this->assertNull($evento->taquilla_id);

        $after = json_decode((string) $evento->after, true);

        $this->assertIsArray($after);
        $this->assertSame(['super_master'], $after['roles']);
        $this->assertSame($entidad->id, (int) $after['entidad']['id']);
        $this->assertSame('SM-'.$usuario->id, $after['entidad']['code']);
        $this->assertArrayNotHasKey('password', $after);

        foreach (['before', 'after', 'context', 'reason_text'] as $columna) {
            $this->assertStringNotContainsString(self::CREDENCIAL_INICIAL, (string) $evento->{$columna});
            $this->assertStringNotContainsString((string) $usuario->password, (string) $evento->{$columna});
        }
    }

    public function test_crea_un_arbol_nuevo_por_cada_identidad(): void
    {
        $this->assertSame(0, $this->provisionar($this->opcionesValidas()));

        $this->definirCredencialInicial(self::CREDENCIAL_ROTADA);

        $this->assertSame(0, $this->provisionar($this->opcionesValidas([
            '--name' => 'Super Dos',
            '--email' => 'super-dos@lotto.test',
            '--reason' => 'Segundo alta por provisioning',
        ])));

        $this->assertSame(2, User::query()->whereIn('email', ['super-uno@lotto.test', 'super-dos@lotto.test'])->count());
        $this->assertSame(2, SuperMaster::query()->count());
        $this->assertSame(2, Operador::query()->where('entidad_tipo', 'super_master')->where('active', true)->count());
        $this->assertSame(2, DB::table('audit_events')->where('action', 'user.created')->count());

        $uno = User::query()->where('email', 'super-uno@lotto.test')->firstOrFail();
        $dos = User::query()->where('email', 'super-dos@lotto.test')->firstOrFail();

        $this->assertTrue(Hash::check(self::CREDENCIAL_INICIAL, (string) $uno->password));
        $this->assertTrue(Hash::check(self::CREDENCIAL_ROTADA, (string) $dos->password));

        $this->assertSame(1, DB::table('audit_events')->where('action', 'user.created')->where('entity_id', $uno->id)->count());
        $this->assertSame(1, DB::table('audit_events')->where('action', 'user.created')->where('entity_id', $dos->id)->count());

        $entidadUno = SuperMaster::query()->where('code', 'SM-'.$uno->id)->firstOrFail();
        $entidadDos = SuperMaster::query()->where('code', 'SM-'.$dos->id)->firstOrFail();

        $this->assertNotSame($entidadUno->id, $entidadDos->id);
        $this->assertSame($uno->id, (int) Operador::query()->where('entidad_id', $entidadUno->id)->value('user_id'));
        $this->assertSame($dos->id, (int) Operador::query()->where('entidad_id', $entidadDos->id)->value('user_id'));
    }

    /**
     * @param  array<string, string>  $opciones
     */
    #[DataProvider('opcionesRechazadas')]
    public function test_rechaza_opciones_invalidas_sin_mutacion(array $opciones): void
    {
        $this->assertRechazoSinMutacion($opciones);
    }

    /**
     * @return array<string, array{0: array<string, string>}>
     */
    public static function opcionesRechazadas(): array
    {
        return [
            'sin nombre' => [['--email' => 'super-uno@lotto.test', '--reason' => 'Alta inicial por provisioning']],
            'nombre en blanco' => [['--name' => '   ', '--email' => 'super-uno@lotto.test', '--reason' => 'Alta inicial por provisioning']],
            'sin email' => [['--name' => 'Super Uno', '--reason' => 'Alta inicial por provisioning']],
            'email en blanco' => [['--name' => 'Super Uno', '--email' => '   ', '--reason' => 'Alta inicial por provisioning']],
            'email con formato invalido' => [['--name' => 'Super Uno', '--email' => 'super-uno-lotto.test', '--reason' => 'Alta inicial por provisioning']],
            'sin motivo' => [['--name' => 'Super Uno', '--email' => 'super-uno@lotto.test']],
            'motivo en blanco' => [['--name' => 'Super Uno', '--email' => 'super-uno@lotto.test', '--reason' => '   ']],
        ];
    }

    public function test_rechaza_email_ya_registrado_sin_mutacion(): void
    {
        User::factory()->create(['email' => 'super-uno@lotto.test']);

        $this->assertRechazoSinMutacion($this->opcionesValidas());
    }

    public function test_rechaza_recorrer_la_misma_identidad_sin_mutacion(): void
    {
        $this->assertSame(0, $this->provisionar($this->opcionesValidas()));

        $this->assertRechazoSinMutacion($this->opcionesValidas());
    }

    public function test_rechaza_duplicado_exacto_tras_provision_doble_sin_mutacion(): void
    {
        $this->assertSame(0, $this->provisionar($this->opcionesValidas()));
        $this->assertSame(0, $this->provisionar($this->opcionesValidas([
            '--name' => 'Super Dos',
            '--email' => 'super-dos@lotto.test',
        ])));

        $this->assertRechazoSinMutacion($this->opcionesValidas());
    }

    public function test_rechaza_credencial_inicial_ausente_sin_mutacion(): void
    {
        $this->definirCredencialInicial(null);

        $this->assertRechazoSinMutacion($this->opcionesValidas());
    }

    public function test_rechaza_credencial_inicial_vacia_sin_mutacion(): void
    {
        $this->definirCredencialInicial('');

        $this->assertRechazoSinMutacion($this->opcionesValidas());
    }

    public function test_rechaza_credencial_inicial_corta_sin_mutacion(): void
    {
        $this->definirCredencialInicial('corta');

        $this->assertRechazoSinMutacion($this->opcionesValidas());
    }

    public function test_rechaza_sin_mutacion_cuando_la_auditoria_falla(): void
    {
        $this->mock(AuditRecorder::class, function (MockInterface $mock): void {
            $mock->shouldReceive('record')->andThrow(
                new AuditWriteException('Unable to persist the audit event.'),
            );
        });

        $this->assertRechazoSinMutacion($this->opcionesValidas());
    }

    public function test_rechaza_sin_mutacion_cuando_la_auditoria_esta_deshabilitada(): void
    {
        config(['audit.enabled' => false]);

        $this->assertRechazoSinMutacion(
            $this->opcionesValidas(),
            'No se creó nada: la auditoría del alta no quedó registrada.',
        );
    }

    public function test_rechaza_sin_mutacion_cuando_la_auditoria_devuelve_un_evento_sin_persistir(): void
    {
        $this->mock(AuditRecorder::class, function (MockInterface $mock): void {
            $mock->shouldReceive('record')->andReturn(new AuditEvent);
        });

        $this->assertRechazoSinMutacion(
            $this->opcionesValidas(),
            'No se creó nada: la auditoría del alta no quedó registrada.',
        );
    }

    public function test_rechaza_con_mensaje_propio_cuando_la_base_falla_al_prevalidar(): void
    {
        app('validator')->setPresenceVerifier($this->verificadorDePresenciaConBaseCaida());

        $this->assertRechazoSinMutacion(
            $this->opcionesValidas(),
            'No se pudo validar el alta: la base de datos no respondió. No se creó nada.',
        );
    }

    /**
     * Verificador de presencia cuya consulta a la base siempre falla: simula la
     * caída de la base durante la pre-validación de unicidad del email.
     */
    private function verificadorDePresenciaConBaseCaida(): PresenceVerifierInterface
    {
        return new class implements PresenceVerifierInterface
        {
            public function getCount($collection, $column, $value, $excludeId = null, $idColumn = null, array $extra = [])
            {
                throw $this->consultaRechazada();
            }

            public function getMultiCount($collection, $column, array $values, array $extra = [])
            {
                throw $this->consultaRechazada();
            }

            private function consultaRechazada(): QueryException
            {
                return new QueryException(
                    'mysql',
                    'select count(*) from `users` where `email` = ?',
                    [],
                    new PDOException('SQLSTATE[HY000] [2002] Connection refused'),
                );
            }
        };
    }

    /**
     * @param  array<string, string>  $opciones
     */
    private function provisionar(array $opciones): int
    {
        return Artisan::call('super-master:provision', $opciones);
    }

    /**
     * @param  array<string, string>  $overrides
     * @return array<string, string>
     */
    private function opcionesValidas(array $overrides = []): array
    {
        return array_merge([
            '--name' => 'Super Uno',
            '--email' => 'super-uno@lotto.test',
            '--reason' => 'Alta inicial por provisioning',
        ], $overrides);
    }

    /**
     * @param  array<string, string>  $opciones
     */
    private function assertRechazoSinMutacion(array $opciones, ?string $mensajeEsperado = null): void
    {
        $antes = $this->conteos();

        $exit = $this->provisionar($opciones);
        $salida = Artisan::output();

        $this->assertNotSame(0, $exit, 'El comando debe fallar cerrado.');
        $this->assertStringNotContainsString(self::CREDENCIAL_INICIAL, $salida);
        $this->assertStringNotContainsString('QueryException', $salida, 'El comando no puede dejar escapar un error crudo de base de datos.');

        if ($mensajeEsperado !== null) {
            $this->assertStringContainsString($mensajeEsperado, $salida);
        }

        $this->assertSame($antes, $this->conteos(), 'Un rechazo no puede dejar filas nuevas.');
    }

    /**
     * @return array<string, int>
     */
    private function conteos(): array
    {
        return [
            'users' => DB::table('users')->count(),
            'super_masters' => DB::table('super_masters')->count(),
            'operadores' => DB::table('operadores')->count(),
            'model_has_roles' => DB::table('model_has_roles')->count(),
            'audit_events' => DB::table('audit_events')->count(),
        ];
    }

    private function definirCredencialInicial(?string $valor): void
    {
        if ($valor === null) {
            putenv('SUPER_MASTER_INITIAL_PASSWORD');
            unset($_ENV['SUPER_MASTER_INITIAL_PASSWORD'], $_SERVER['SUPER_MASTER_INITIAL_PASSWORD']);

            return;
        }

        putenv('SUPER_MASTER_INITIAL_PASSWORD='.$valor);
        $_ENV['SUPER_MASTER_INITIAL_PASSWORD'] = $valor;
        $_SERVER['SUPER_MASTER_INITIAL_PASSWORD'] = $valor;
    }
}
