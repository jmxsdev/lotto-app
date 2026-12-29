<?php

namespace Tests\Feature;

use App\Audit\AuditAction;
use App\Audit\AuditChainHasher;
use App\Audit\AuditContext;
use App\Audit\AuditEventData;
use App\Audit\AuditReason;
use App\Audit\AuditRecorder;
use App\Audit\AuditRedactor;
use App\Audit\AuditScope;
use App\Exceptions\AuditValidationException;
use App\Exceptions\AuditWriteException;
use App\Models\AuditEvent;
use App\Models\Banca;
use App\Models\Master;
use App\Models\SuperMaster;
use App\Models\User;
use App\Services\AuditQueryService;
use Carbon\CarbonImmutable;
use Database\Seeders\RolesAndPermissionsSeeder;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Lotto\Kernel\Auditoria\Domain\SobreEventoAuditoria;
use Lotto\Kernel\Auditoria\Domain\TipoActorAuditoria;
use Lotto\KernelLaravel\Auditoria\GrabadorEventosAuditoria;
use Lotto\KernelLaravel\Auditoria\VerificadorCadenaAuditoria;
use RuntimeException;
use Tests\TestCase;

/**
 * Contrato del adaptador de auditoría del paquete `kernel-laravel`.
 *
 * El adaptador es una fachada fina sobre las implementaciones de la app:
 * escritura (`AuditRecorder`), lectura (`AuditQueryService`) y verificación de
 * la cadena (`AuditChainHasher`). Estos tests comprueban que delegar desde el
 * paquete no cambia lo observable: misma fila persistida, mismo fail-closed,
 * mismo alcance de lectura y misma lectura de la cadena que `audit:verify`.
 */
class AdaptadorAuditoriaTest extends TestCase
{
    use RefreshDatabase;

    private static bool $fallarInsercion = false;

    protected function setUp(): void
    {
        parent::setUp();

        AuditEvent::creating(static function (): void {
            if (self::$fallarInsercion) {
                throw new RuntimeException('fallo forzado de inserción de auditoría');
            }
        });

        self::$fallarInsercion = false;

        Storage::fake('local');

        config([
            'audit.enabled' => true,
            'audit.hash_chain' => false,
            'audit.archive.disk' => 'local',
            'audit.retention.archive_path' => 'audit/archive',
            'audit.retention.connection' => DB::getDefaultConnection(),
        ]);
    }

    protected function tearDown(): void
    {
        self::$fallarInsercion = false;
        Auth::forgetGuards();

        parent::tearDown();
    }

    // Escritura

    public function test_registrar_persiste_la_misma_fila_que_el_recorder_de_la_app(): void
    {
        $this->contexto()->captureRequest($this->peticion([
            'X-Request-Id' => 'req-12345678',
            'X-Panel' => '1',
            'User-Agent' => 'phpunit-agent',
        ]));
        Auth::setUser($this->actor());

        $ocurrido = new DateTimeImmutable('2026-11-05 12:00:00', new DateTimeZone('UTC'));

        $directo = app(AuditRecorder::class)->record(
            AuditAction::BancaUpdated,
            $this->datosDeEvento('uuid-desde-recorder', $ocurrido),
        );

        $adaptador = $this->grabador()->registrar(
            AuditAction::BancaUpdated,
            $this->datosDeEvento('uuid-desde-adaptador', $ocurrido),
        );

        $this->assertNotNull($directo);
        $this->assertNotNull($adaptador);

        $filaAdaptador = $this->filaAlmacenada($adaptador->id);

        $this->assertSame($this->filaAlmacenada($directo->id), $filaAdaptador);

        // La redacción, el actor y el alcance viajan intactos por el adaptador.
        $this->assertSame('j***@example.com', $filaAdaptador['actor_label']);
        $this->assertSame(['master'], $filaAdaptador['actor_roles']);
        $this->assertSame(3, $filaAdaptador['banca_id']);
        $this->assertSame(AuditRedactor::REDACTED, $filaAdaptador['before']['password']);
        $this->assertSame(AuditRedactor::REDACTED, $filaAdaptador['after']['token']);
        $this->assertSame(AuditRedactor::REDACTED, $filaAdaptador['context']['clave_cierre']);
        $this->assertSame('PUT /api/v1/bancas/{banca}', $filaAdaptador['context']['route']);
        $this->assertSame('req-12345678', $filaAdaptador['request_id']);
        $this->assertSame('job-42', $filaAdaptador['job_id']);
        $this->assertSame('data_correction', $filaAdaptador['reason_code']);
    }

    public function test_accion_discordante_se_rechaza_sin_dejar_fila(): void
    {
        try {
            $this->grabador()->registrar(
                AuditAction::BancaUpdated,
                new AuditEventData(action: AuditAction::GameUpdated),
            );
            $this->fail('Un evento con acción discordante debió rechazarse.');
        } catch (AuditValidationException $exception) {
            $this->assertSame('action', array_key_first($exception->errors()));
        }

        $this->assertDatabaseCount('audit_events', 0);
    }

    public function test_registrar_critico_sin_transaccion_exige_transaccion_y_no_deja_fila(): void
    {
        DB::commit();

        try {
            $this->grabador()->registrarCritico(
                AuditAction::AuthLoginSucceeded,
                new AuditEventData(action: AuditAction::AuthLoginSucceeded),
            );
            $this->fail('La escritura crítica debió exigir una transacción activa.');
        } catch (AuditWriteException) {
            // Esperado: fail-closed sin transacción de negocio.
        } finally {
            if (DB::transactionLevel() === 0) {
                DB::beginTransaction();
            }
        }

        $this->assertDatabaseCount('audit_events', 0);
    }

    public function test_registrar_critico_con_fallo_forzado_revierte_tambien_la_escritura_de_negocio(): void
    {
        self::$fallarInsercion = true;

        try {
            DB::transaction(function (): void {
                Banca::factory()->create();

                $this->grabador()->registrarCritico(
                    AuditAction::BancaCreated,
                    new AuditEventData(action: AuditAction::BancaCreated),
                );
            });
            $this->fail('La inserción forzada debió abortar la transacción.');
        } catch (AuditWriteException) {
            // Esperado: la escritura crítica nunca oculta un fallo de auditoría.
        } finally {
            self::$fallarInsercion = false;
        }

        $this->assertDatabaseCount('audit_events', 0);
        $this->assertDatabaseCount('bancas', 0);
    }

    public function test_auditoria_deshabilitada_no_escribe_en_ninguna_via(): void
    {
        config(['audit.enabled' => false]);

        $this->assertNull($this->grabador()->registrar(
            AuditAction::BancaUpdated,
            new AuditEventData(action: AuditAction::BancaUpdated),
        ));

        $this->assertNull($this->grabador()->registrarMejorEsfuerzo(
            AuditAction::BancaUpdated,
            new AuditEventData(action: AuditAction::BancaUpdated),
        ));

        $this->assertSame(0, $this->grabador()->registrarLote(
            AuditAction::BancaUpdated,
            [new AuditEventData(action: AuditAction::BancaUpdated)],
        ));

        $critico = $this->grabador()->registrarCritico(
            AuditAction::AuthLoginSucceeded,
            new AuditEventData(action: AuditAction::AuthLoginSucceeded),
        );

        $this->assertFalse($critico->exists);
        $this->assertDatabaseCount('audit_events', 0);
    }

    public function test_registrar_critico_persistido_deja_la_fila_escrita_en_la_transaccion_de_negocio(): void
    {
        $evento = DB::transaction(fn () => $this->grabador()->registrarCriticoPersistido(
            AuditAction::AuthLoginSucceeded,
            new AuditEventData(action: AuditAction::AuthLoginSucceeded, eventUuid: 'uuid-critico-persistido'),
        ));

        $this->assertTrue($evento->exists);
        $this->assertNotNull($evento->getKey());
        $this->assertDatabaseHas('audit_events', [
            'id' => $evento->getKey(),
            'event_uuid' => 'uuid-critico-persistido',
            'action' => 'auth.login_succeeded',
        ]);
        $this->assertDatabaseCount('audit_events', 1);
    }

    public function test_registrar_critico_persistido_con_auditoria_deshabilitada_falla_sin_dejar_fila(): void
    {
        config(['audit.enabled' => false]);

        try {
            DB::transaction(fn () => $this->grabador()->registrarCriticoPersistido(
                AuditAction::AuthLoginSucceeded,
                new AuditEventData(action: AuditAction::AuthLoginSucceeded),
            ));
            $this->fail('La vía crítica persistida debió fallar con la auditoría deshabilitada.');
        } catch (AuditWriteException $exception) {
            $this->assertSame('El evento de auditoría no quedó persistido.', $exception->getMessage());
        }

        $this->assertDatabaseCount('audit_events', 0);
    }

    public function test_registrar_critico_persistido_sin_transaccion_no_degrada_a_mejor_esfuerzo(): void
    {
        DB::commit();

        try {
            $this->grabador()->registrarCriticoPersistido(
                AuditAction::AuthLoginSucceeded,
                new AuditEventData(action: AuditAction::AuthLoginSucceeded),
            );
            $this->fail('La vía crítica persistida debió exigir una transacción activa.');
        } catch (AuditWriteException $exception) {
            $this->assertSame('Audit critical writes require an active transaction.', $exception->getMessage());
        } finally {
            if (DB::transactionLevel() === 0) {
                DB::beginTransaction();
            }
        }

        $this->assertDatabaseCount('audit_events', 0);
    }

    public function test_un_tipo_de_actor_desconocido_se_rechaza_sin_dejar_fila(): void
    {
        $tipoDesconocido = new class implements TipoActorAuditoria
        {
            public function valor(): string
            {
                return 'desconocido';
            }
        };

        $sobre = new SobreEventoAuditoria(
            action: AuditAction::AuthLoginSucceeded,
            actorType: $tipoDesconocido,
        );

        try {
            DB::transaction(fn () => $this->grabador()->registrarCritico(AuditAction::AuthLoginSucceeded, $sobre));
            $this->fail('Un tipo de actor fuera del conjunto cerrado debió rechazarse.');
        } catch (AuditValidationException $exception) {
            $this->assertSame('actor_type', array_key_first($exception->errors()));
            $this->assertSame('El tipo de actor no es válido.', $exception->getMessage());
        }

        $this->assertDatabaseCount('audit_events', 0);
    }

    public function test_mismo_event_uuid_registra_una_sola_fila(): void
    {
        $datos = new AuditEventData(
            action: AuditAction::BancaUpdated,
            eventUuid: (string) Str::uuid(),
        );

        $primero = $this->grabador()->registrar(AuditAction::BancaUpdated, $datos);
        $segundo = $this->grabador()->registrar(AuditAction::BancaUpdated, $datos);

        $this->assertNotNull($primero);
        $this->assertNotNull($segundo);
        $this->assertSame($primero->id, $segundo->id);
        $this->assertDatabaseCount('audit_events', 1);
    }

    public function test_lote_con_duplicados_cuenta_los_aceptados_sin_duplicar(): void
    {
        $uuid = (string) Str::uuid();

        $aceptados = $this->grabador()->registrarLote(AuditAction::BancaUpdated, [
            new AuditEventData(action: AuditAction::BancaUpdated, eventUuid: $uuid),
            new AuditEventData(action: AuditAction::BancaUpdated),
            new AuditEventData(action: AuditAction::BancaUpdated, eventUuid: $uuid),
        ]);

        $this->assertSame(3, $aceptados);
        $this->assertDatabaseCount('audit_events', 2);
    }

    // Cadena de hash

    public function test_cadena_activa_encadena_los_eventos_y_la_verificacion_la_declara_integra(): void
    {
        config(['audit.hash_chain' => true]);

        $primero = DB::transaction(fn () => $this->grabador()->registrarCritico(
            AuditAction::AuthLoginSucceeded,
            new AuditEventData(action: AuditAction::AuthLoginSucceeded, eventUuid: 'evento-cadena-1'),
        ));

        $segundo = DB::transaction(fn () => $this->grabador()->registrarCritico(
            AuditAction::AuthLogout,
            new AuditEventData(action: AuditAction::AuthLogout, eventUuid: 'evento-cadena-2'),
        ));

        $this->assertNull($primero->prev_hash);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', (string) $primero->hash);
        $this->assertSame($primero->hash, $segundo->prev_hash);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', (string) $segundo->hash);

        $estado = DB::table('audit_chain_state')->where('id', 1)->first();

        $this->assertSame($segundo->id, (int) $estado->last_event_id);
        $this->assertSame($segundo->hash, $estado->last_hash);

        $verificacion = $this->verificador()->verificarCadena();

        $this->assertTrue($verificacion['hash_chain']);
        $this->assertTrue($verificacion['ok']);
        $this->assertSame(2, $verificacion['checked']);
        $this->assertNull($verificacion['first_broken_id']);
    }

    public function test_sin_cadena_las_filas_no_guardan_hash_y_la_verificacion_no_recorre_eventos(): void
    {
        $evento = $this->grabador()->registrar(
            AuditAction::BancaUpdated,
            new AuditEventData(action: AuditAction::BancaUpdated),
        );

        $this->assertNotNull($evento);
        $this->assertNull($evento->hash);
        $this->assertNull($evento->prev_hash);

        $verificacion = $this->verificador()->verificarCadena();

        $this->assertFalse($verificacion['hash_chain']);
        $this->assertSame(0, $verificacion['checked']);
        $this->assertNull($verificacion['first_broken_id']);
        // Sin cadena activa no hay nada que declarar: `ok` no afirma integridad.
        $this->assertNull($verificacion['ok']);
    }

    public function test_cadena_integra_coincide_con_el_comando_de_verificacion(): void
    {
        config(['audit.hash_chain' => true]);

        $this->sembrarCadena([
            ['2026-01-01 12:00:00', 'siembra-1'],
            ['2026-01-02 12:00:00', 'siembra-2'],
            ['2026-01-03 12:00:00', 'siembra-3'],
        ]);

        $adaptador = $this->verificador()->verificarCadena();

        $this->assertTrue($adaptador['ok']);
        $this->assertSame(3, $adaptador['checked']);
        $this->assertNull($adaptador['first_broken_id']);

        $this->artisan('audit:verify')->assertExitCode(0);

        $this->assertMismaVerificacionQueElComando($adaptador);
    }

    public function test_cadena_rota_reporta_el_primer_id_y_coincide_con_el_comando(): void
    {
        config(['audit.hash_chain' => true]);

        $ids = $this->sembrarCadena([
            ['2026-01-01 12:00:00', 'siembra-1'],
            ['2026-01-02 12:00:00', 'siembra-2'],
            ['2026-01-03 12:00:00', 'siembra-3'],
        ], indiceRoto: 1);

        $adaptador = $this->verificador()->verificarCadena();

        $this->assertTrue($adaptador['hash_chain']);
        $this->assertFalse($adaptador['ok']);
        $this->assertSame(2, $adaptador['checked']);
        $this->assertSame($ids[1], $adaptador['first_broken_id']);

        $this->artisan('audit:verify')->assertExitCode(1);

        $this->assertMismaVerificacionQueElComando($adaptador);
    }

    public function test_verificacion_con_rango_compara_la_primera_fila_contra_el_hash_previo_al_rango(): void
    {
        config(['audit.hash_chain' => true]);

        $this->sembrarCadena([
            ['2026-01-01 12:00:00', 'siembra-1'],
            ['2026-01-02 12:00:00', 'siembra-2'],
            ['2026-01-03 12:00:00', 'siembra-3'],
        ]);

        $adaptador = $this->verificador()->verificarCadena('2026-01-02');

        $this->assertTrue($adaptador['ok']);
        $this->assertSame(2, $adaptador['checked']);
        $this->assertNull($adaptador['first_broken_id']);

        $this->artisan('audit:verify', ['--from' => '2026-01-02'])->assertExitCode(0);

        $this->assertMismaVerificacionQueElComando($adaptador);
    }

    // Lectura

    public function test_consulta_acotada_no_expone_eventos_de_otra_banca_ni_globales(): void
    {
        $this->sembrarRoles();

        $bancaPropia = Banca::factory()->create();
        $bancaAjena = Banca::factory()->create();
        $usuario = User::factory()->withRole('banca')->create(['banca_id' => $bancaPropia->id]);

        $this->registrarEventoDeBanca($bancaPropia->id, '2026-11-04 12:00:00');
        $reciente = $this->registrarEventoDeBanca($bancaPropia->id, '2026-11-06 12:00:00');
        $this->registrarEventoDeBanca($bancaAjena->id, '2026-11-05 12:00:00');
        $this->registrarEventoGlobal('2026-11-05 12:00:00');

        $pagina = $this->consulta()->page($usuario, []);

        $this->assertSame([$reciente->id, $reciente->id - 1], array_column($pagina['data'], 'id'));
        $this->assertNull($pagina['next_cursor']);

        $filtrada = $this->consulta()->query($usuario, ['action' => 'banca.updated'])->pluck('id')->all();

        $this->assertSame([$reciente->id, $reciente->id - 1], $filtrada);
    }

    public function test_super_master_ve_su_arbol_y_los_eventos_globales(): void
    {
        $this->sembrarRoles();

        $super = User::factory()->withRole('super_master')->create();
        $superId = $this->superEntityFor($super)->id;

        $bancaPropia = Banca::factory()->create([
            'master_id' => Master::factory()->create(['super_master_id' => $superId])->id,
        ]);
        $bancaAjena = Banca::factory()->create([
            'master_id' => Master::factory()->create([
                'super_master_id' => SuperMaster::factory()->create()->id,
            ])->id,
        ]);

        $propio = $this->registrarEventoDeBanca($bancaPropia->id, '2026-11-05 12:00:00');
        $this->registrarEventoDeBanca($bancaAjena->id, '2026-11-05 12:00:00');
        $global = $this->registrarEventoGlobal('2026-11-06 12:00:00');

        $ids = array_column($this->consulta()->page($super, [])['data'], 'id');

        sort($ids);

        $this->assertSame([$propio->id, $global->id], $ids);
    }

    public function test_lectura_enmascara_secretos_serializa_igual_y_rechaza_cursor_corrupto(): void
    {
        $this->sembrarRoles();

        $banca = Banca::factory()->create();
        $usuario = User::factory()->withRole('banca')->create(['banca_id' => $banca->id]);

        // Fila cruda: la re-redacción de lectura debe enmascarar igual que la
        // redacción de escritura, sin desenmascarar nada.
        $evento = AuditEvent::create([
            'event_uuid' => (string) Str::uuid(),
            'schema_version' => 1,
            'occurred_at' => CarbonImmutable::parse('2026-11-05 12:00:00', 'UTC'),
            'actor_type' => 'user',
            'actor_id' => null,
            'actor_label' => null,
            'actor_roles' => null,
            'action' => 'banca.updated',
            'entity_type' => 'banca',
            'entity_id' => $banca->id,
            'banca_id' => $banca->id,
            'grupo_id' => null,
            'agencia_id' => null,
            'taquilla_id' => null,
            'before' => ['password' => 'super-secreto', 'email' => 'victima@test.com'],
            'after' => ['mac_address' => 'AA:BB:CC:DD:EE:FF', 'activation_code' => '12345678'],
            'context' => ['device_fingerprint' => 'huella-cruda'],
            'reason_code' => null,
            'reason_text' => null,
            'ip' => '190.0.0.1',
            'user_agent' => 'phpunit',
            'request_id' => null,
            'job_id' => null,
            'hash' => null,
            'prev_hash' => null,
        ]);

        $fila = $this->consulta()->page($usuario, [])['data'][0];

        $this->assertSame(AuditRedactor::REDACTED, $fila['before']['password']);
        $this->assertSame('v***@test.com', $fila['before']['email']);
        $this->assertSame('AA:BB:CC:**:**:**', $fila['after']['mac_address']);
        $this->assertSame('****5678', $fila['after']['activation_code']);

        $codificado = (string) json_encode($fila);

        $this->assertStringNotContainsString('super-secreto', $codificado);
        $this->assertStringNotContainsString('huella-cruda', $codificado);
        $this->assertStringNotContainsString('AA:BB:CC:DD:EE:FF', $codificado);

        $this->assertSame(
            app(AuditQueryService::class)->toArray($evento->fresh()),
            $this->consulta()->toArray($evento->fresh()),
        );

        try {
            $this->consulta()->page($usuario, [], 25, 'no-es-un-cursor');
            $this->fail('Un cursor corrupto debe rechazarse con 422.');
        } catch (ValidationException $exception) {
            $this->assertSame(422, $exception->status);
            $this->assertArrayHasKey('cursor', $exception->errors());
        }
    }

    // Guardas de arquitectura

    public function test_los_adaptadores_no_escriben_directo_ni_registran_observers(): void
    {
        $archivos = glob(base_path('packages/kernel-laravel/src/Auditoria/*.php')) ?: [];

        $this->assertNotEmpty($archivos, 'El adaptador de auditoría debe existir en el paquete.');

        $escrituraDirecta = "/table\('audit_events'\)[^;]*?->(?:insert|insertOrIgnore|update|delete)\s*\(/s";

        foreach ($archivos as $archivo) {
            $contenido = (string) file_get_contents($archivo);
            $nombre = basename($archivo);

            $this->assertStringNotContainsString(
                'AuditEvent::create',
                $contenido,
                "La escritura de auditoría debe delegar en el recorder, no en el modelo ({$nombre}).",
            );
            $this->assertStringNotContainsString(
                'AuditEvent::observe',
                $contenido,
                "El adaptador no debe registrar observers globales ({$nombre}).",
            );
            $this->assertSame(
                0,
                preg_match($escrituraDirecta, $contenido),
                "El adaptador no debe escribir en `audit_events` por su cuenta ({$nombre}).",
            );
        }
    }

    // Ayudas

    private function grabador(): GrabadorEventosAuditoria
    {
        return app(GrabadorEventosAuditoria::class);
    }

    private function verificador(): VerificadorCadenaAuditoria
    {
        return app(VerificadorCadenaAuditoria::class);
    }

    private function consulta(): AuditQueryService
    {
        return app(AuditQueryService::class);
    }

    private function contexto(): AuditContext
    {
        return app(AuditContext::class);
    }

    /**
     * @param  array<string, string>  $headers
     */
    private function peticion(array $headers = []): Request
    {
        $server = ['REMOTE_ADDR' => '190.0.0.1'];

        foreach ($headers as $name => $value) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
        }

        $request = Request::create('/api/v1/bancas/5', 'PUT', [], [], [], $server);
        $request->setRouteResolver(static fn () => new Route(['PUT'], 'api/v1/bancas/{banca}', []));

        return $request;
    }

    private function actor(int $id = 7, string $email = 'jdoe@example.com', array $roles = ['master']): User
    {
        $user = new User(['name' => 'J Doe', 'email' => $email]);
        $user->id = $id;
        $user->setRelation('roles', collect(array_map(
            static fn (string $role): object => (object) ['name' => $role],
            $roles,
        )));

        return $user;
    }

    private function datosDeEvento(string $uuid, DateTimeImmutable $ocurrido): AuditEventData
    {
        return new AuditEventData(
            action: AuditAction::BancaUpdated,
            eventUuid: $uuid,
            occurredAt: $ocurrido,
            entityType: 'banca',
            entityId: 5,
            scope: new AuditScope(bancaId: 3),
            before: ['name' => 'Anterior', 'password' => 'secret'],
            after: ['name' => 'Nueva', 'token' => 'abc123'],
            context: ['filters' => ['name' => 'Nueva'], 'clave_cierre' => '9876'],
            reasonCode: AuditReason::DataCorrection->value,
            reasonText: 'Corrección token=abc123',
            jobId: 'job-42',
        );
    }

    private function registrarEventoDeBanca(int $bancaId, string $ocurrido): AuditEvent
    {
        $evento = $this->grabador()->registrar(AuditAction::BancaUpdated, new AuditEventData(
            action: AuditAction::BancaUpdated,
            occurredAt: new DateTimeImmutable($ocurrido, new DateTimeZone('UTC')),
            entityType: 'banca',
            entityId: $bancaId,
            scope: new AuditScope(bancaId: $bancaId),
        ));

        $this->assertNotNull($evento);

        return $evento;
    }

    private function registrarEventoGlobal(string $ocurrido): AuditEvent
    {
        $evento = $this->grabador()->registrar(AuditAction::ExchangeRateUpdated, new AuditEventData(
            action: AuditAction::ExchangeRateUpdated,
            occurredAt: new DateTimeImmutable($ocurrido, new DateTimeZone('UTC')),
            entityType: 'exchange_rate',
            entityId: 1,
        ));

        $this->assertNotNull($evento);

        return $evento;
    }

    /**
     * @return array<string, mixed>
     */
    private function filaAlmacenada(int $id): array
    {
        $fila = (array) DB::table('audit_events')->where('id', $id)->first();

        foreach (['actor_roles', 'before', 'after', 'context'] as $columna) {
            if (isset($fila[$columna]) && is_string($fila[$columna])) {
                $fila[$columna] = json_decode($fila[$columna], true);
            }
        }

        foreach (['schema_version', 'actor_id', 'entity_id', 'banca_id', 'grupo_id', 'agencia_id', 'taquilla_id'] as $columna) {
            if (($fila[$columna] ?? null) !== null) {
                $fila[$columna] = (int) $fila[$columna];
            }
        }

        unset($fila['id'], $fila['event_uuid'], $fila['hash'], $fila['prev_hash']);

        return $fila;
    }

    private function sembrarRoles(): void
    {
        // El evento de sincronización del catálogo no debe ensuciar los fixtures.
        config(['audit.enabled' => false]);
        $this->seed(RolesAndPermissionsSeeder::class);
        config(['audit.enabled' => true]);
    }

    /**
     * Inserta una secuencia encadenada y sincroniza `audit_chain_state`.
     *
     * Los triggers append-only bloquean UPDATE: la rotura se siembra al
     * insertar, nunca actualizando una fila existente.
     *
     * @param  array<int, array{0: string, 1: string}>  $eventos  [occurred_at, event_uuid]
     * @return array<int, int>
     */
    private function sembrarCadena(array $eventos, ?int $indiceRoto = null): array
    {
        $hasher = new AuditChainHasher;
        $prevHash = null;
        $ultimoHash = null;
        $ids = [];

        foreach ($eventos as $indice => [$ocurrido, $uuid]) {
            $fila = $this->filaDeCadena($uuid, $ocurrido);
            $hash = $indice === $indiceRoto
                ? str_repeat('f', 64)
                : $hasher->hash($prevHash, $fila);

            $ids[] = $this->insertarFilaCruda($fila, $prevHash, $hash);
            $prevHash = $hash;
            $ultimoHash = $hash;
        }

        DB::table('audit_chain_state')->where('id', 1)->update([
            'last_event_id' => end($ids),
            'last_hash' => $ultimoHash,
            'updated_at' => now(),
        ]);

        return $ids;
    }

    /**
     * @return array<string, mixed>
     */
    private function filaDeCadena(string $uuid, string $ocurrido): array
    {
        return [
            'event_uuid' => $uuid,
            'schema_version' => 1,
            'occurred_at' => $ocurrido,
            'actor_type' => 'system',
            'actor_id' => null,
            'actor_label' => 'command:audit:verify',
            'actor_roles' => [],
            'action' => 'game.updated',
            'entity_type' => 'juego',
            'entity_id' => 1,
            'banca_id' => null,
            'grupo_id' => null,
            'agencia_id' => null,
            'taquilla_id' => null,
            'before' => null,
            'after' => null,
            'context' => null,
            'reason_code' => null,
            'reason_text' => null,
            'ip' => null,
            'user_agent' => null,
            'request_id' => null,
            'job_id' => null,
        ];
    }

    /**
     * @param  array<string, mixed>  $fila
     */
    private function insertarFilaCruda(array $fila, ?string $prevHash, string $hash): int
    {
        foreach (['actor_roles', 'before', 'after', 'context'] as $columna) {
            if ($fila[$columna] !== null) {
                $fila[$columna] = json_encode(
                    $fila[$columna],
                    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
                );
            }
        }

        $fila['prev_hash'] = $prevHash;
        $fila['hash'] = $hash;

        return (int) DB::table('audit_events')->insertGetId($fila);
    }

    /**
     * @param  array{ok: bool, hash_chain: bool, checked: int, first_broken_id: int|null}  $adaptador
     */
    private function assertMismaVerificacionQueElComando(array $adaptador): void
    {
        $comando = $this->ultimoContextoDeCadenaVerificada();

        $this->assertSame($adaptador['ok'], $comando['ok']);
        $this->assertSame($adaptador['hash_chain'], $comando['hash_chain']);
        $this->assertSame($adaptador['checked'], $comando['checked']);
        $this->assertSame($adaptador['first_broken_id'], $comando['first_broken_id']);
    }

    /**
     * @return array<string, mixed>
     */
    private function ultimoContextoDeCadenaVerificada(): array
    {
        $evento = DB::table('audit_events')
            ->where('action', 'audit.chain_verified')
            ->orderByDesc('id')
            ->first();

        $this->assertNotNull($evento, 'El comando debe registrar `audit.chain_verified`.');

        return json_decode((string) $evento->context, true, flags: JSON_THROW_ON_ERROR);
    }
}
