<?php

namespace Tests\Feature;

use App\Audit\AuditRecorder;
use App\Exceptions\AuditWriteException;
use App\Models\AuditEvent;
use App\Models\Operador;
use App\Models\SystemAdmin;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\PresenceVerifierInterface;
use Lotto\KernelLaravel\Persistencia\ResolverActor;
use Mockery\MockInterface;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Alta del principal de sistema por CLI.
 *
 * Una invocación crea usuario + fila de sistema + rol `system_admin` +
 * auditoría en una sola transacción, sin fila en `operadores` y sin rol de
 * negocio. Cualquier rechazo deja las tablas sin cambios y nunca deja escapar
 * un error crudo de base de datos ni el valor de la credencial inicial.
 */
class ProvisionSystemAdminByCliTest extends TestCase
{
    use RefreshDatabase;

    private const CREDENCIAL_INICIAL = 'Credencial-Inicial-Solo-Tests';

    private const CREDENCIAL_ROTADA = 'Credencial-Rotada-Solo-Tests';

    private const CREDENCIAL_CORTA = 'Secr3to';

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

    public function test_crea_usuario_fila_de_sistema_rol_y_auditoria_en_una_sola_transaccion(): void
    {
        $exit = $this->provisionar($this->opcionesValidas());

        $this->assertSame(0, $exit);

        $salida = Artisan::output();

        $this->assertStringContainsString('sistema-uno@lotto.test', $salida);
        $this->assertStringNotContainsString(self::CREDENCIAL_INICIAL, $salida);

        $usuario = User::query()->where('email', 'sistema-uno@lotto.test')->firstOrFail();

        $this->assertSame('Sistema Uno', $usuario->name);
        $this->assertTrue($usuario->active);
        $this->assertTrue(Hash::check(self::CREDENCIAL_INICIAL, (string) $usuario->password));

        $fila = SystemAdmin::query()->where('user_id', $usuario->id)->firstOrFail();

        $this->assertSame($usuario->id, (int) $fila->user_id);
        $this->assertSame($usuario->id, (int) $fila->user->id);

        $this->assertSame(['system_admin'], $usuario->getRoleNames()->all());
        $this->assertTrue($usuario->hasRole('system_admin'));
        $this->assertSame('system_admin', $usuario->primaryRole());
        $this->assertTrue(Role::query()->where('name', 'system_admin')->where('guard_name', 'api')->exists());

        $this->assertSame(0, Operador::query()->where('user_id', $usuario->id)->count());

        $actor = app(ResolverActor::class)->para($usuario->fresh());

        $this->assertTrue($actor->esSistema());
        $this->assertNull($actor->rol);
        $this->assertNull($actor->nivel);
        $this->assertSame([], $actor->raices());

        $eventos = DB::table('audit_events')->where('action', 'user.created')->get();

        $this->assertCount(1, $eventos);

        $evento = $eventos->first();

        $this->assertSame('system', $evento->actor_type);
        $this->assertNull($evento->actor_id);
        $this->assertSame('command:system-admin:provision', $evento->actor_label);
        $this->assertSame('user', $evento->entity_type);
        $this->assertSame($usuario->id, (int) $evento->entity_id);
        $this->assertSame('Alta inicial por provisioning', $evento->reason_text);
        $this->assertNull($evento->banca_id);
        $this->assertNull($evento->grupo_id);
        $this->assertNull($evento->agencia_id);
        $this->assertNull($evento->taquilla_id);

        $after = json_decode((string) $evento->after, true);

        $this->assertIsArray($after);
        $this->assertArrayNotHasKey('password', $after);
        $this->assertArrayNotHasKey('remember_token', $after);
        $this->assertSame(['system_admin'], $after['roles']);
        $this->assertSame('system_admin', $after['system_admin']['tipo']);
        $this->assertSame($fila->id, (int) $after['system_admin']['id']);
        $this->assertSame($usuario->id, (int) $after['system_admin']['user_id']);

        foreach (['before', 'after', 'context', 'reason_text'] as $columna) {
            $this->assertStringNotContainsString(self::CREDENCIAL_INICIAL, (string) $evento->{$columna});
            $this->assertStringNotContainsString((string) $usuario->password, (string) $evento->{$columna});
        }
    }

    public function test_crea_un_principal_de_sistema_nuevo_por_cada_identidad(): void
    {
        $this->assertSame(0, $this->provisionar($this->opcionesValidas()));

        $this->definirCredencialInicial(self::CREDENCIAL_ROTADA);

        $this->assertSame(0, $this->provisionar($this->opcionesValidas([
            '--name' => 'Sistema Dos',
            '--email' => 'sistema-dos@lotto.test',
            '--reason' => 'Segundo alta por provisioning',
        ])));

        $this->assertSame(2, User::query()->whereIn('email', ['sistema-uno@lotto.test', 'sistema-dos@lotto.test'])->count());
        $this->assertSame(2, SystemAdmin::query()->count());
        $this->assertSame(0, Operador::query()->count());
        $this->assertSame(2, DB::table('audit_events')->where('action', 'user.created')->count());

        $uno = User::query()->where('email', 'sistema-uno@lotto.test')->firstOrFail();
        $dos = User::query()->where('email', 'sistema-dos@lotto.test')->firstOrFail();

        $this->assertTrue(Hash::check(self::CREDENCIAL_INICIAL, (string) $uno->password));
        $this->assertTrue(Hash::check(self::CREDENCIAL_ROTADA, (string) $dos->password));

        $this->assertSame(1, DB::table('audit_events')->where('action', 'user.created')->where('entity_id', $uno->id)->count());
        $this->assertSame(1, DB::table('audit_events')->where('action', 'user.created')->where('entity_id', $dos->id)->count());

        $filaUno = SystemAdmin::query()->where('user_id', $uno->id)->firstOrFail();
        $filaDos = SystemAdmin::query()->where('user_id', $dos->id)->firstOrFail();

        $this->assertNotSame($filaUno->id, $filaDos->id);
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
            'sin nombre' => [['--email' => 'sistema-uno@lotto.test', '--reason' => 'Alta inicial por provisioning']],
            'nombre en blanco' => [['--name' => '   ', '--email' => 'sistema-uno@lotto.test', '--reason' => 'Alta inicial por provisioning']],
            'sin email' => [['--name' => 'Sistema Uno', '--reason' => 'Alta inicial por provisioning']],
            'email en blanco' => [['--name' => 'Sistema Uno', '--email' => '   ', '--reason' => 'Alta inicial por provisioning']],
            'email con formato invalido' => [['--name' => 'Sistema Uno', '--email' => 'sistema-uno-lotto.test', '--reason' => 'Alta inicial por provisioning']],
            'sin motivo' => [['--name' => 'Sistema Uno', '--email' => 'sistema-uno@lotto.test']],
            'motivo en blanco' => [['--name' => 'Sistema Uno', '--email' => 'sistema-uno@lotto.test', '--reason' => '   ']],
        ];
    }

    public function test_rechaza_email_ya_registrado_sin_mutacion(): void
    {
        User::factory()->create(['email' => 'sistema-uno@lotto.test']);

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
            '--name' => 'Sistema Dos',
            '--email' => 'sistema-dos@lotto.test',
        ])));

        $this->assertRechazoSinMutacion($this->opcionesValidas());
    }

    public function test_rechaza_credencial_inicial_ausente_sin_mutacion(): void
    {
        $this->assertRechazoDeCredencial(null);
    }

    public function test_rechaza_credencial_inicial_vacia_sin_mutacion(): void
    {
        $this->assertRechazoDeCredencial('   ');
    }

    public function test_rechaza_credencial_inicial_corta_sin_mutacion(): void
    {
        $this->assertRechazoDeCredencial(self::CREDENCIAL_CORTA);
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

    public function test_el_alta_es_solo_por_comando_y_no_hay_ruta_http_de_sistema(): void
    {
        $this->assertArrayHasKey('system-admin:provision', Artisan::all());

        foreach (Route::getRoutes() as $ruta) {
            $this->assertStringNotContainsString('system-admin', $ruta->uri());
        }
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
        return Artisan::call('system-admin:provision', $opciones);
    }

    /**
     * @param  array<string, string>  $overrides
     * @return array<string, string>
     */
    private function opcionesValidas(array $overrides = []): array
    {
        return array_merge([
            '--name' => 'Sistema Uno',
            '--email' => 'sistema-uno@lotto.test',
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
     * Credencial inicial rechazada: sin mutación, con el nombre de la variable
     * y el mínimo en el mensaje, y sin el valor rechazado en la salida.
     */
    private function assertRechazoDeCredencial(?string $valor): void
    {
        $this->definirCredencialInicial($valor);

        $antes = $this->conteos();

        $exit = $this->provisionar($this->opcionesValidas());
        $salida = Artisan::output();

        $this->assertNotSame(0, $exit, 'El comando debe fallar cerrado.');
        $this->assertStringContainsString('SYSTEM_ADMIN_INITIAL_PASSWORD', $salida);
        $this->assertStringContainsString('mínimo 8', $salida);
        $this->assertStringNotContainsString('QueryException', $salida);

        if ($valor !== null && trim($valor) !== '') {
            $this->assertStringNotContainsString($valor, $salida);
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
            'system_admins' => DB::table('system_admins')->count(),
            'operadores' => DB::table('operadores')->count(),
            'model_has_roles' => DB::table('model_has_roles')->count(),
            'audit_events' => DB::table('audit_events')->count(),
        ];
    }

    private function definirCredencialInicial(?string $valor): void
    {
        if ($valor === null) {
            putenv('SYSTEM_ADMIN_INITIAL_PASSWORD');
            unset($_ENV['SYSTEM_ADMIN_INITIAL_PASSWORD'], $_SERVER['SYSTEM_ADMIN_INITIAL_PASSWORD']);

            return;
        }

        putenv('SYSTEM_ADMIN_INITIAL_PASSWORD='.$valor);
        $_ENV['SYSTEM_ADMIN_INITIAL_PASSWORD'] = $valor;
        $_SERVER['SYSTEM_ADMIN_INITIAL_PASSWORD'] = $valor;
    }
}
