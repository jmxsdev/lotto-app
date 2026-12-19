<?php

namespace Tests\Feature;

use App\Exceptions\ClaveCierreInvalidaException;
use App\Models\Apuesta;
use App\Models\AuditEvent;
use App\Models\Banca;
use App\Models\ClaveOperativa;
use App\Models\Juego;
use App\Models\Pago;
use App\Models\Taquilla;
use App\Models\User;
use App\Services\CierreService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use RuntimeException;
use Tests\TestCase;

/**
 * D-12 — clave operativa self-service.
 *
 * GET/PUT /api/v1/usuarios/clave-cierre operan sobre la clave de la entidad
 * del operador activo del usuario, nunca sobre `users.clave_cierre`. El
 * re-cierre usa la clave propia de cada taquilla; la fachada permite a un
 * operador de taquilla configurar esa clave.
 */
class ClaveCierreTest extends TestCase
{
    use RefreshDatabase;

    private static bool $failAudit = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);

        AuditEvent::creating(static function (): void {
            if (self::$failAudit) {
                throw new RuntimeException('forced audit insert failure');
            }
        });
    }

    protected function tearDown(): void
    {
        self::$failAudit = false;

        parent::tearDown();
    }

    // ==================================================
    // Helpers
    // ==================================================

    private function superUser(): User
    {
        $super = User::where('email', 'super@lotto.com')->first();
        $super->assignRole('super_master');

        return $super;
    }

    private function masterUser(): User
    {
        $master = User::where('email', 'master@lotto.com')->first();
        $master->assignRole('master');
        // El master administra la banca sembrada (cadena de la taquilla TT001)
        Banca::where('code', 'BT001')->update(['master_id' => $this->masterEntityFor($master)->id]);

        return $master;
    }

    private function bancaUser(): User
    {
        $user = User::where('email', 'banca@lotto.com')->first();
        $user->assignRole('banca');

        return $user;
    }

    private function grupoUser(): User
    {
        $user = User::where('email', 'grupo@lotto.com')->first();
        $user->assignRole('grupo');

        return $user;
    }

    private function agenciaUser(): User
    {
        $user = User::where('email', 'agencia@lotto.com')->first();
        $user->assignRole('agencia');

        return $user;
    }

    private function taquillaUser(): User
    {
        $user = User::where('email', 'taquilla@lotto.com')->first();
        $user->assignRole('taquilla');

        return $user;
    }

    private function taquillaSeeded(): Taquilla
    {
        return Taquilla::where('code', 'TT001')->first();
    }

    private function configurarClaveDeUsuario(User $user, string $clave): ClaveOperativa
    {
        $operador = $user->operador;
        $this->assertNotNull($operador, 'El usuario de prueba debe tener un operador activo.');

        return ClaveOperativa::updateOrCreate(
            [
                'entidad_tipo' => $operador->entidad_tipo,
                'entidad_id' => (int) $operador->entidad_id,
                'tipo' => 'cierre_caja',
            ],
            [
                'hash' => Hash::make($clave),
                'activa' => true,
            ],
        );
    }

    private function claveEntidad(User $user): ?ClaveOperativa
    {
        $operador = $user->operador;

        return ClaveOperativa::query()
            ->where('entidad_tipo', $operador->entidad_tipo)
            ->where('entidad_id', (int) $operador->entidad_id)
            ->where('tipo', 'cierre_caja')
            ->first();
    }

    private function auditEvent(string $action): AuditEvent
    {
        return AuditEvent::query()->where('action', $action)->latest('id')->firstOrFail();
    }

    // ==================================================
    // PUT — primera configuración (hash, nunca texto plano)
    // ==================================================

    public function test_primera_configuracion_guarda_hash_en_la_entidad_y_nunca_texto_plano()
    {
        $user = $this->bancaUser();

        $response = $this->actingAs($user, 'sanctum')
            ->putJson('/api/v1/usuarios/clave-cierre', [
                'clave_nueva' => '123456',
                'reason_code' => 'business_decision',
            ]);

        $response->assertStatus(200)
            ->assertExactJson(['clave_configurada' => true]);

        $clave = $this->claveEntidad($user);

        $this->assertNotNull($clave, 'La clave debe quedar guardada en la entidad del operador.');
        $this->assertNotSame('123456', $clave->hash, 'La clave no debe persistir en texto plano.');
        $this->assertTrue(Hash::check('123456', $clave->hash), 'Debe persistir un hash verificable.');
        $this->assertNull($user->fresh()->clave_cierre, 'La fachada no debe escribir users.clave_cierre.');
    }

    public function test_hash_no_se_serializa_en_las_respuestas()
    {
        $user = $this->bancaUser();
        $this->configurarClaveDeUsuario($user, '123456');

        // GET /user (auth:sanctum): el payload no incluye el hash
        $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/user')
            ->assertStatus(200)
            ->assertJsonMissingPath('clave_cierre');

        // GET /users (super_master): ningún usuario del listado expone el hash
        $response = $this->actingAs($this->superUser(), 'sanctum')
            ->getJson('/api/v1/users');

        $response->assertStatus(200);

        $usuarios = $response->json();
        $this->assertIsArray($usuarios, 'El listado de usuarios debe ser un arreglo.');
        $this->assertNotEmpty($usuarios, 'El listado debe contener usuarios para verificar la serialización.');
        foreach ($usuarios as $usuario) {
            $this->assertArrayNotHasKey('clave_cierre', $usuario, 'clave_cierre no debe serializarse en el listado.');
        }
    }

    // ==================================================
    // PUT — cambio de clave (exige clave_actual)
    // ==================================================

    public function test_cambio_con_clave_actual_correcta_actualiza_la_clave()
    {
        $user = $this->bancaUser();
        $this->configurarClaveDeUsuario($user, '123456');

        $response = $this->actingAs($user, 'sanctum')
            ->putJson('/api/v1/usuarios/clave-cierre', [
                'clave_actual' => '123456',
                'clave_nueva' => '654321',
                'reason_code' => 'security_incident',
            ]);

        $response->assertStatus(200)
            ->assertExactJson(['clave_configurada' => true]);

        $clave = $this->claveEntidad($user);

        $this->assertTrue(Hash::check('654321', $clave->hash), 'La nueva clave debe quedar vigente.');
        $this->assertFalse(Hash::check('123456', $clave->hash), 'La clave anterior debe quedar invalidada.');
    }

    public function test_cambio_con_clave_actual_incorrecta_responde_422_y_no_cambia()
    {
        $user = $this->bancaUser();
        $this->configurarClaveDeUsuario($user, '123456');

        $response = $this->actingAs($user, 'sanctum')
            ->putJson('/api/v1/usuarios/clave-cierre', [
                'clave_actual' => '999999',
                'clave_nueva' => '654321',
                'reason_code' => 'business_decision',
            ]);

        $response->assertStatus(422)
            ->assertJsonPath('message', 'La clave actual no coincide.');

        $clave = $this->claveEntidad($user);

        $this->assertTrue(Hash::check('123456', $clave->hash), 'La clave debe permanecer intacta.');
        $this->assertDatabaseMissing('audit_events', ['action' => 'clave_operativa.updated']);
    }

    public function test_cambio_sin_clave_actual_responde_422()
    {
        $user = $this->bancaUser();
        $this->configurarClaveDeUsuario($user, '123456');

        $response = $this->actingAs($user, 'sanctum')
            ->putJson('/api/v1/usuarios/clave-cierre', [
                'clave_nueva' => '654321',
                'reason_code' => 'business_decision',
            ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors('clave_actual');
    }

    public function test_el_motivo_es_obligatorio()
    {
        $user = $this->bancaUser();

        $response = $this->actingAs($user, 'sanctum')
            ->putJson('/api/v1/usuarios/clave-cierre', ['clave_nueva' => '123456']);

        $response->assertStatus(422)
            ->assertJsonValidationErrors('reason_code');

        $this->assertNull($this->claveEntidad($user), 'Sin motivo no debe guardarse la clave.');
    }

    // ==================================================
    // Auditoría — clave_operativa.updated
    // ==================================================

    public function test_primera_configuracion_emite_clave_operativa_updated_sin_exponer_la_clave()
    {
        $actor = $this->bancaUser();
        $banca = Banca::where('code', 'BT001')->first();

        $this->actingAs($actor, 'sanctum')
            ->putJson('/api/v1/usuarios/clave-cierre', [
                'clave_nueva' => '123456',
                'reason_code' => 'business_decision',
            ])
            ->assertStatus(200);

        $event = $this->auditEvent('clave_operativa.updated');
        $attributes = (string) json_encode($event->getAttributes());

        $this->assertSame('user', $event->actor_type);
        $this->assertSame($actor->id, $event->actor_id);
        $this->assertSame('b***@lotto.com', $event->actor_label);
        $this->assertNotSame($actor->email, $event->actor_label);
        $this->assertSame(['banca'], $event->actor_roles);
        $this->assertSame('clave_operativa', $event->entity_type);
        $this->assertSame($banca->id, $event->entity_id);

        // Scope derivado de la entidad objetivo.
        $this->assertSame($banca->id, $event->banca_id);
        $this->assertNull($event->grupo_id);
        $this->assertNull($event->agencia_id);
        $this->assertNull($event->taquilla_id);

        // Antes/después sin material de la clave.
        $this->assertFalse($event->before['configurada']);
        $this->assertTrue($event->after['configurada']);

        $this->assertArrayNotHasKey('clave_cierre', $event->getAttributes());
        $this->assertStringNotContainsString('clave_nueva', $attributes);
        $this->assertStringNotContainsString('clave_actual', $attributes);
        $this->assertStringNotContainsString('123456', $attributes);
        $this->assertStringNotContainsString($this->claveEntidad($actor)->hash, $attributes);
    }

    public function test_cambio_emite_clave_operativa_updated_con_motivo_sin_exponer_la_clave()
    {
        $actor = $this->bancaUser();
        $this->configurarClaveDeUsuario($actor, '123456');

        $this->actingAs($actor, 'sanctum')
            ->putJson('/api/v1/usuarios/clave-cierre', [
                'clave_actual' => '123456',
                'clave_nueva' => '654321',
                'reason_code' => 'security_incident',
                'reason_text' => 'Rotación trimestral de la clave',
            ])
            ->assertStatus(200);

        $event = $this->auditEvent('clave_operativa.updated');
        $attributes = (string) json_encode($event->getAttributes());

        $this->assertSame($actor->id, $event->actor_id);
        $this->assertSame('clave_operativa', $event->entity_type);
        $this->assertSame('security_incident', $event->reason_code);
        $this->assertSame('Rotación trimestral de la clave', $event->reason_text);
        $this->assertTrue($event->before['configurada']);
        $this->assertTrue($event->after['configurada']);

        $this->assertStringNotContainsString('123456', $attributes);
        $this->assertStringNotContainsString('654321', $attributes);
        $this->assertStringNotContainsString($this->claveEntidad($actor)->hash, $attributes);
    }

    public function test_cambio_hace_rollback_si_falla_la_auditoria()
    {
        $actor = $this->bancaUser();
        $this->configurarClaveDeUsuario($actor, '123456');

        $hashAnterior = $this->claveEntidad($actor)->hash;

        self::$failAudit = true;

        $response = $this->actingAs($actor, 'sanctum')
            ->putJson('/api/v1/usuarios/clave-cierre', [
                'clave_actual' => '123456',
                'clave_nueva' => '654321',
                'reason_code' => 'business_decision',
            ]);

        $response->assertStatus(500);

        $clave = $this->claveEntidad($actor);

        $this->assertSame($hashAnterior, $clave->hash, 'El fallo de auditoría debe revertir la clave.');
        $this->assertTrue(Hash::check('123456', $clave->hash));
        $this->assertFalse(Hash::check('654321', $clave->hash));
        $this->assertDatabaseMissing('audit_events', ['action' => 'clave_operativa.updated']);
    }

    // ==================================================
    // PUT — formato del PIN (4 a 8 dígitos)
    // ==================================================

    public function test_formato_invalido_responde_422()
    {
        $user = $this->bancaUser();

        foreach (['123', '123456789', 'abcdef', '12ab56'] as $claveInvalida) {
            $response = $this->actingAs($user, 'sanctum')
                ->putJson('/api/v1/usuarios/clave-cierre', [
                    'clave_nueva' => $claveInvalida,
                    'reason_code' => 'business_decision',
                ]);

            $response->assertStatus(422)
                ->assertJsonValidationErrors('clave_nueva');
        }

        $this->assertNull($this->claveEntidad($user), 'Ninguna clave inválida debe persistirse.');
    }

    public function test_pin_de_4_y_8_digitos_se_acepta()
    {
        // 4 dígitos (límite inferior) con un usuario
        $this->actingAs($this->bancaUser(), 'sanctum')
            ->putJson('/api/v1/usuarios/clave-cierre', [
                'clave_nueva' => '1111',
                'reason_code' => 'business_decision',
            ])
            ->assertStatus(200)
            ->assertExactJson(['clave_configurada' => true]);

        // 8 dígitos (límite superior) con otro usuario elegible
        $master = $this->masterUser();

        $this->actingAs($master, 'sanctum')
            ->putJson('/api/v1/usuarios/clave-cierre', [
                'clave_nueva' => '12345678',
                'reason_code' => 'business_decision',
            ])
            ->assertStatus(200)
            ->assertExactJson(['clave_configurada' => true]);

        $this->assertTrue(Hash::check('12345678', $this->claveEntidad($master)->hash));
    }

    // ==================================================
    // GET — estado booleano (nunca el hash)
    // ==================================================

    public function test_get_estado_booleano_sin_exponer_el_hash()
    {
        $user = $this->bancaUser();

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/usuarios/clave-cierre')
            ->assertStatus(200)
            ->assertExactJson(['clave_configurada' => false]);

        $this->configurarClaveDeUsuario($user, '123456');

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/usuarios/clave-cierre')
            ->assertStatus(200)
            ->assertExactJson(['clave_configurada' => true])
            ->assertJsonMissingPath('clave_cierre');
    }

    // ==================================================
    // Roles: gestión self-only; la taquilla no configura clave
    // ==================================================

    public function test_los_roles_con_entidad_gestionan_su_clave_y_la_taquilla_no()
    {
        $actores = [
            $this->superUser(),
            $this->masterUser(),
            $this->bancaUser(),
            $this->grupoUser(),
            $this->agenciaUser(),
        ];

        foreach ($actores as $actor) {
            $this->actingAs($actor, 'sanctum')
                ->getJson('/api/v1/usuarios/clave-cierre')
                ->assertStatus(200);
        }

        $this->actingAs($this->taquillaUser(), 'sanctum')
            ->getJson('/api/v1/usuarios/clave-cierre')
            ->assertStatus(403);
    }

    public function test_usuario_sin_permiso_ni_entidad_recibe_403()
    {
        $sinRol = User::factory()->create();

        $this->actingAs($sinRol, 'sanctum')
            ->getJson('/api/v1/usuarios/clave-cierre')
            ->assertStatus(403);
    }

    // ==================================================
    // Self-service: el PUT solo afecta al autenticado
    // ==================================================

    public function test_self_service_solo_afecta_al_autenticado()
    {
        $banca = $this->bancaUser();
        $master = $this->masterUser();

        $this->actingAs($banca, 'sanctum')
            ->putJson('/api/v1/usuarios/clave-cierre', [
                'clave_nueva' => '111111',
                'reason_code' => 'business_decision',
            ])
            ->assertStatus(200);

        $this->assertTrue(Hash::check('111111', $this->claveEntidad($banca)->hash));
        $this->assertNull($this->claveEntidad($master), 'El PUT de un usuario no debe alterar la clave de otro.');
    }

    // ==================================================
    // Corrección de un cierre usando la fachada del panel
    // ==================================================

    public function test_la_banca_configura_su_clave_en_la_fachada_y_la_taquilla_corrige_con_ella()
    {
        // DEMO01 está activa y tiene MAC/fingerprint para verify.mac.
        $taquillaActor = User::where('email', 'demo@lotto.com')->firstOrFail();
        $bancaActor = $this->bancaUser();
        $taquilla = Taquilla::where('code', 'DEMO01')->firstOrFail();

        $headers = [
            'X-Device-MAC' => '00:1A:2B:3C:4D:5E',
            'X-Device-Fingerprint' => 'demo-device-001',
        ];

        $juego = Juego::where('slug', 'lotto-activo')->firstOrFail();

        $apuesta = Apuesta::create([
            'taquilla_id' => $taquilla->id,
            'juego_id' => $juego->id,
            'combinacion' => ['animal' => 'Perro'],
            'amount_bs' => 100,
            'amount_usd' => 0,
            'exchange_rate_applied' => 36.50,
            'total_bs_equivalent' => 100,
            'estado' => 'pendiente',
            'fecha_hora' => now()->subHour(),
            'sorteo_hora' => now()->addHour(),
        ]);

        Pago::create([
            'taquilla_id' => $taquilla->id,
            'apuesta_id' => $apuesta->id,
            'amount_bs' => 100,
            'amount_usd' => 0,
            'exchange_rate_applied' => 36.50,
            'tipo' => 'ingreso',
            'moneda' => 'bs',
            'metodo_pago' => 'efectivo',
            'concepto' => 'Compra de apuesta',
            'created_by' => $this->superUser()->id,
        ]);

        // La banca configura la clave de su entidad desde la fachada.
        $this->actingAs($bancaActor, 'sanctum')
            ->putJson('/api/v1/usuarios/clave-cierre', [
                'clave_nueva' => '4321',
                'reason_code' => 'business_decision',
            ])
            ->assertStatus(200);

        $this->assertTrue(Hash::check('4321', $this->claveEntidad($bancaActor)->hash));

        // La taquilla no puede configurar clave desde la fachada.
        $this->actingAs($taquillaActor, 'sanctum')
            ->withHeaders($headers)
            ->putJson('/api/v1/usuarios/clave-cierre', [
                'clave_nueva' => '9999',
                'reason_code' => 'business_decision',
            ])
            ->assertStatus(403);

        // Primer cierre del día: no pide clave.
        $primero = $this->actingAs($taquillaActor, 'sanctum')
            ->withHeaders($headers)
            ->postJson('/api/v1/cierre');

        $primero->assertStatus(201)
            ->assertJsonPath('reclosed', false);

        $id = (int) $primero->json('id');

        // Corrección del cierre emitido: valida la clave del ancestro (banca)
        // configurada en la fachada.
        $corregido = $this->actingAs($taquillaActor, 'sanctum')
            ->withHeaders($headers)
            ->putJson("/api/v1/cierre/{$id}/corregir", [
                'clave_cierre' => '4321',
                'reason_code' => 'data_correction',
            ]);

        $corregido->assertStatus(200)
            ->assertJsonPath('id', $id);
    }

    // ==================================================
    // CierreService::validarClaveCierre — ancestro más cercano
    // ==================================================

    private function servicio(): CierreService
    {
        return app(CierreService::class);
    }

    public function test_validar_clave_acepta_clave_del_ancestro_mas_cercano()
    {
        $taquilla = $this->taquillaSeeded();
        $this->configurarClaveCierreAncestro($taquilla, '123456');

        $this->servicio()->validarClaveCierre($taquilla->id, '123456', $this->superUser());
        $this->addToAssertionCount(1);
    }

    public function test_validar_clave_rechaza_clave_incorrecta()
    {
        $taquilla = $this->taquillaSeeded();
        $this->configurarClaveCierreAncestro($taquilla, '123456');

        $this->expectException(RuntimeException::class);

        $this->servicio()->validarClaveCierre($taquilla->id, '999999', $this->superUser());
    }

    public function test_validar_clave_usa_el_ancestro_mas_cercano()
    {
        $taquilla = $this->taquillaSeeded();
        $this->configurarClaveCierreAncestro($taquilla, '111111', 'cierre_caja', 'banca');
        $this->configurarClaveCierreAncestro($taquilla, '222222', 'cierre_caja', 'grupo');

        $this->servicio()->validarClaveCierre($taquilla->id, '222222', $this->superUser());

        try {
            $this->servicio()->validarClaveCierre($taquilla->id, '111111', $this->superUser());
            $this->fail('La clave de la banca no debe ganar si el grupo tiene clave.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Clave incorrecta', $e->getMessage());
        }
    }

    public function test_validar_clave_usa_super_master_si_no_hay_clave_mas_cercana()
    {
        $taquilla = $this->taquillaSeeded();
        $this->configurarClaveCierreAncestro($taquilla, '333333', 'cierre_caja', 'super_master');

        $this->servicio()->validarClaveCierre($taquilla->id, '333333', $this->superUser());
        $this->addToAssertionCount(1);
    }

    public function test_validar_clave_no_usa_claves_legacy_de_usuarios()
    {
        $taquilla = $this->taquillaSeeded();

        // Claves legacy en users.clave_cierre: no participan del cierre.
        $this->bancaUser()->update(['clave_cierre' => Hash::make('123456')]);
        $this->masterUser()->update(['clave_cierre' => Hash::make('654321')]);
        $this->superUser()->update(['clave_cierre' => Hash::make('1111')]);

        try {
            $this->servicio()->validarClaveCierre($taquilla->id, '123456', $this->superUser());
            $this->fail('Las claves legacy de usuarios no deben validar el cierre.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('ni sus ancestros', $e->getMessage());
        }

        // La clave operativa de la banca sí participa.
        $this->configurarClaveCierreAncestro($taquilla, '123456');

        $this->servicio()->validarClaveCierre($taquilla->id, '123456', $this->superUser());
        $this->addToAssertionCount(1);
    }

    public function test_validar_clave_rechaza_clave_de_otro_arbol()
    {
        $taquilla = $this->taquillaSeeded();
        $this->configurarClaveCierreAncestro($taquilla, '123456');

        $otraBanca = Banca::create([
            'name' => 'Banca Otra Clave',
            'code' => 'BTOC01',
            'created_by' => $this->superUser()->id,
            'master_id' => $this->masterEntityFor($this->masterUser())->id,
        ]);
        $this->configurarClaveEntidad('banca', (int) $otraBanca->id, '555555');

        try {
            $this->servicio()->validarClaveCierre($taquilla->id, '555555', $this->superUser());
            $this->fail('La clave de otra banca no debe validar.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Clave incorrecta', $e->getMessage());
        }

        $this->servicio()->validarClaveCierre($taquilla->id, '123456', $this->superUser());
        $this->addToAssertionCount(1);
    }

    public function test_el_lockout_es_por_taquilla_y_no_por_la_clave_de_la_banca()
    {
        $taquilla = $this->taquillaSeeded();
        $otra = Taquilla::create([
            'name' => 'Taquilla Lockout',
            'code' => 'TTLOC01',
            'grupo_id' => $taquilla->grupo_id,
            'active' => true,
        ]);

        $this->configurarClaveCierreAncestro($taquilla, '123456');

        $actor = $this->superUser();

        for ($intento = 1; $intento <= 4; $intento++) {
            try {
                $this->servicio()->validarClaveCierre($taquilla->id, '999999', $actor);
            } catch (RuntimeException) {
                // fallo esperado
            }
        }

        try {
            $this->servicio()->validarClaveCierre($taquilla->id, '999999', $actor);
            $this->fail('El quinto fallo debe bloquear la taquilla.');
        } catch (ClaveCierreInvalidaException $e) {
            $this->assertSame(ClaveCierreInvalidaException::LOCKOUT, $e->motivo);
            $this->assertSame('banca', $e->claveEntidadTipo);
        }

        $this->assertDatabaseHas('intentos_clave_operativa', [
            'user_id' => $actor->id,
            'entidad_tipo' => 'taquilla',
            'entidad_id' => $taquilla->id,
            'tipo' => 'cierre_caja',
            'intentos_fallidos' => 5,
        ]);

        // La otra taquilla de la misma banca sigue operable: el lockout es por taquilla.
        $this->servicio()->validarClaveCierre($otra->id, '123456', $actor);
        $this->addToAssertionCount(1);
    }
}
