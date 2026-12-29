<?php

namespace Lotto\Kernel\Tests\Auditoria;

use DateTimeImmutable;
use DateTimeZone;
use Lotto\Kernel\Auditoria\Application\PreparadorEventoAuditoria;
use Lotto\Kernel\Auditoria\Domain\AccionAuditoria;
use Lotto\Kernel\Auditoria\Domain\AccionCatalogo;
use Lotto\Kernel\Auditoria\Domain\ActorResuelto;
use Lotto\Kernel\Auditoria\Domain\AlcanceEventoAuditoria;
use Lotto\Kernel\Auditoria\Domain\CatalogoAcciones;
use Lotto\Kernel\Auditoria\Domain\CodigoMotivo;
use Lotto\Kernel\Auditoria\Domain\Excepcion\AccionFueraDelCatalogo;
use Lotto\Kernel\Auditoria\Domain\Excepcion\EventoInvalido;
use Lotto\Kernel\Auditoria\Domain\Excepcion\TipoEntidadNoDefinido;
use Lotto\Kernel\Auditoria\Domain\PoliticaMotivo;
use Lotto\Kernel\Auditoria\Domain\PrioridadAuditoria;
use Lotto\Kernel\Auditoria\Domain\RedactorDatosSensibles;
use Lotto\Kernel\Auditoria\Domain\SobreEventoAuditoria;
use PHPUnit\Framework\TestCase;

final class AccionDePruebaPreparador implements AccionAuditoria
{
    public function __construct(private readonly string $valor) {}

    public function valor(): string
    {
        return $this->valor;
    }

    public function dominio(): string
    {
        return explode('.', $this->valor, 2)[0];
    }
}

final class PreparadorEventoAuditoriaTest extends TestCase
{
    private PreparadorEventoAuditoria $preparador;

    protected function setUp(): void
    {
        parent::setUp();

        $this->preparador = new PreparadorEventoAuditoria(
            new CatalogoAcciones([
                new AccionCatalogo(
                    accion: 'banca.updated',
                    prioridad: PrioridadAuditoria::P1,
                    politicaMotivo: PoliticaMotivo::Opcional,
                    tipoEntidad: 'banca',
                ),
                new AccionCatalogo(
                    accion: 'user.deleted',
                    prioridad: PrioridadAuditoria::P0,
                    politicaMotivo: PoliticaMotivo::Requerido,
                    tipoEntidad: 'user',
                ),
                new AccionCatalogo(
                    accion: 'auth.login_failed',
                    prioridad: PrioridadAuditoria::P0,
                    politicaMotivo: PoliticaMotivo::Automatico,
                    tipoEntidad: null,
                    motivoAutomatico: CodigoMotivo::IncidenteSeguridad,
                ),
                new AccionCatalogo(
                    accion: 'entity.profile_updated',
                    prioridad: PrioridadAuditoria::P1,
                    politicaMotivo: PoliticaMotivo::Opcional,
                    tipoEntidadDefinido: false,
                ),
            ]),
            new RedactorDatosSensibles,
        );
    }

    public function test_normaliza_un_evento_completo_y_lo_deja_listo_para_persistir(): void
    {
        $sobre = $this->preparador->preparar(
            accion: new AccionDePruebaPreparador('banca.updated'),
            entrada: new SobreEventoAuditoria(
                action: new AccionDePruebaPreparador('banca.updated'),
                eventUuid: 'uuid-1',
                occurredAt: new DateTimeImmutable('2026-11-05 15:04:05', new DateTimeZone('UTC')),
                entityId: 5,
                scope: new AlcanceEventoAuditoria(bancaId: 3),
                before: ['name' => 'Anterior', 'password' => 'secret'],
                after: ['name' => 'Nueva', 'token' => 'abc123'],
                context: ['filters' => ['name' => 'Nueva'], 'clave_cierre' => '9876'],
                reasonCode: 'data_correction',
                reasonText: 'Corrección token=abc123',
                jobId: 'job-42',
            ),
            actor: new ActorResuelto('user', 7, 'jdoe@example.com', ['master']),
            contextoAdicional: ['route' => 'PUT /api/v1/bancas/{banca}', 'request_id' => 'req-12345678'],
            ip: '190.0.0.1',
            agenteUsuario: 'phpunit-agent',
        );

        $fila = $sobre->aFila();

        $this->assertSame('uuid-1', $fila['event_uuid']);
        $this->assertSame('user', $fila['actor_type']);
        $this->assertSame(7, $fila['actor_id']);
        $this->assertSame('j***@example.com', $fila['actor_label']);
        $this->assertSame(['master'], $fila['actor_roles']);
        $this->assertSame('banca', $fila['entity_type']);
        $this->assertSame(5, $fila['entity_id']);
        $this->assertSame(3, $fila['banca_id']);
        $this->assertSame('data_correction', $fila['reason_code']);
        $this->assertSame('req-12345678', $fila['request_id']);
        $this->assertSame('job-42', $fila['job_id']);
        $this->assertSame('190.0.0.1', $fila['ip']);
        $this->assertSame('phpunit-agent', $fila['user_agent']);

        $this->assertSame(RedactorDatosSensibles::REDACTADO, $fila['before']['password']);
        $this->assertSame('Anterior', $fila['before']['name']);
        $this->assertSame(RedactorDatosSensibles::REDACTADO, $fila['after']['token']);
        $this->assertSame(['name' => 'Nueva'], $fila['context']['filters']);
        $this->assertSame(RedactorDatosSensibles::REDACTADO, $fila['context']['clave_cierre']);
        $this->assertSame('PUT /api/v1/bancas/{banca}', $fila['context']['route']);
        $this->assertArrayNotHasKey('request_id', $fila['context']);
        $this->assertArrayNotHasKey('job_id', $fila['context']);
        $this->assertArrayNotHasKey('reason_code', $fila['context']);
        $this->assertArrayNotHasKey('reason_text', $fila['context']);
        $this->assertStringNotContainsString('abc123', (string) $fila['reason_text']);
    }

    public function test_la_accion_declarada_debe_coincidir_con_la_del_sobre(): void
    {
        try {
            $this->preparador->preparar(
                accion: new AccionDePruebaPreparador('banca.updated'),
                entrada: new SobreEventoAuditoria(new AccionDePruebaPreparador('user.deleted')),
                actor: new ActorResuelto('user'),
            );
            $this->fail('Un sobre con acción discordante debió rechazarse.');
        } catch (EventoInvalido $excepcion) {
            $this->assertSame('action', $excepcion->campo());
            $this->assertSame('La acción del evento no coincide.', $excepcion->mensaje());
        }
    }

    public function test_una_accion_fuera_del_catalogo_se_rechaza(): void
    {
        $this->expectException(AccionFueraDelCatalogo::class);

        $this->preparador->preparar(
            accion: new AccionDePruebaPreparador('user.hacked'),
            entrada: new SobreEventoAuditoria(new AccionDePruebaPreparador('user.hacked')),
            actor: new ActorResuelto('user'),
        );
    }

    public function test_el_motivo_requerido_sin_codigo_se_rechaza(): void
    {
        try {
            $this->preparador->preparar(
                accion: new AccionDePruebaPreparador('user.deleted'),
                entrada: new SobreEventoAuditoria(new AccionDePruebaPreparador('user.deleted')),
                actor: new ActorResuelto('user'),
            );
            $this->fail('Un evento sin motivo requerido debió rechazarse.');
        } catch (EventoInvalido $excepcion) {
            $this->assertSame('reason_code', $excepcion->campo());
            $this->assertSame('El motivo es requerido para esta acción.', $excepcion->mensaje());
        }
    }

    public function test_el_motivo_automatico_se_completa_desde_el_catalogo(): void
    {
        $sobre = $this->preparador->preparar(
            accion: new AccionDePruebaPreparador('auth.login_failed'),
            entrada: new SobreEventoAuditoria(new AccionDePruebaPreparador('auth.login_failed')),
            actor: new ActorResuelto('user'),
        );

        $this->assertSame('security_incident', $sobre->aFila()['reason_code']);
    }

    public function test_el_motivo_tomado_del_contexto_se_valida_contra_el_conjunto_cerrado(): void
    {
        try {
            $this->preparador->preparar(
                accion: new AccionDePruebaPreparador('banca.updated'),
                entrada: new SobreEventoAuditoria(new AccionDePruebaPreparador('banca.updated')),
                actor: new ActorResuelto('user'),
                contextoAdicional: ['reason_code' => 'texto libre'],
            );
            $this->fail('Un código de motivo desconocido debió rechazarse.');
        } catch (EventoInvalido $excepcion) {
            $this->assertSame('reason_code', $excepcion->campo());
            $this->assertSame('El motivo no es válido.', $excepcion->mensaje());
        }
    }

    public function test_el_motivo_del_contexto_completa_el_sobre_y_sale_a_sus_columnas(): void
    {
        $sobre = $this->preparador->preparar(
            accion: new AccionDePruebaPreparador('user.deleted'),
            entrada: new SobreEventoAuditoria(new AccionDePruebaPreparador('user.deleted')),
            actor: new ActorResuelto('user'),
            contextoAdicional: [
                'reason_code' => 'employee_offboarding',
                'reason_text' => 'Baja voluntaria',
                'job_id' => 'job-9',
            ],
        );

        $fila = $sobre->aFila();

        $this->assertSame('employee_offboarding', $fila['reason_code']);
        $this->assertSame('Baja voluntaria', $fila['reason_text']);
        $this->assertSame('job-9', $fila['job_id']);
        $this->assertNull($fila['context']);
    }

    public function test_el_tipo_de_entidad_por_defecto_sale_del_catalogo(): void
    {
        $sobre = $this->preparador->preparar(
            accion: new AccionDePruebaPreparador('banca.updated'),
            entrada: new SobreEventoAuditoria(new AccionDePruebaPreparador('banca.updated')),
            actor: new ActorResuelto('user'),
        );

        $this->assertSame('banca', $sobre->aFila()['entity_type']);
        $this->assertNull($sobre->aFila()['banca_id']);
    }

    public function test_una_accion_sin_tipo_de_entidad_por_defecto_no_persiste_un_tipo_inventado(): void
    {
        $this->expectException(TipoEntidadNoDefinido::class);

        $this->preparador->preparar(
            accion: new AccionDePruebaPreparador('entity.profile_updated'),
            entrada: new SobreEventoAuditoria(new AccionDePruebaPreparador('entity.profile_updated')),
            actor: new ActorResuelto('user'),
        );
    }

    public function test_el_actor_se_normaliza_y_se_trunca(): void
    {
        $sobre = $this->preparador->preparar(
            accion: new AccionDePruebaPreparador('banca.updated'),
            entrada: new SobreEventoAuditoria(new AccionDePruebaPreparador('banca.updated')),
            actor: new ActorResuelto('system', null, 'system:job:1', []),
            agenteUsuario: str_repeat('a', 600),
        );

        $fila = $sobre->aFila();

        $this->assertSame('system', $fila['actor_type']);
        $this->assertSame('system:job:1', $fila['actor_label']);
        $this->assertSame([], $fila['actor_roles']);
        $this->assertSame(512, mb_strlen((string) $fila['user_agent']));
    }

    public function test_un_tipo_de_actor_fuera_del_conjunto_cerrado_se_rechaza(): void
    {
        foreach (['desconocido', ''] as $tipo) {
            try {
                $this->preparador->preparar(
                    accion: new AccionDePruebaPreparador('banca.updated'),
                    entrada: new SobreEventoAuditoria(new AccionDePruebaPreparador('banca.updated')),
                    actor: new ActorResuelto($tipo, 7, 'system:job:1', ['master']),
                );
                $this->fail("Un actor de tipo [{$tipo}] fuera del conjunto cerrado debió rechazarse.");
            } catch (EventoInvalido $excepcion) {
                $this->assertSame('actor_type', $excepcion->campo());
                $this->assertSame('El tipo de actor no es válido.', $excepcion->mensaje());
            }
        }
    }

    public function test_el_transporte_del_sobre_se_preserva_cuando_la_aplicacion_no_lo_aporta(): void
    {
        $sobre = $this->preparador->preparar(
            accion: new AccionDePruebaPreparador('banca.updated'),
            entrada: new SobreEventoAuditoria(
                action: new AccionDePruebaPreparador('banca.updated'),
                ip: '190.0.0.9',
                userAgent: 'agente-del-sobre',
            ),
            actor: new ActorResuelto('user'),
        );

        $fila = $sobre->aFila();

        $this->assertSame('190.0.0.9', $fila['ip']);
        $this->assertSame('agente-del-sobre', $fila['user_agent']);
    }

    public function test_el_transporte_aportado_por_la_aplicacion_tiene_prioridad_sobre_el_del_sobre(): void
    {
        $sobre = $this->preparador->preparar(
            accion: new AccionDePruebaPreparador('banca.updated'),
            entrada: new SobreEventoAuditoria(
                action: new AccionDePruebaPreparador('banca.updated'),
                ip: '190.0.0.9',
                userAgent: 'agente-del-sobre',
            ),
            actor: new ActorResuelto('user'),
            ip: '190.0.0.1',
            agenteUsuario: 'agente-de-la-aplicacion',
        );

        $fila = $sobre->aFila();

        $this->assertSame('190.0.0.1', $fila['ip']);
        $this->assertSame('agente-de-la-aplicacion', $fila['user_agent']);
    }

    public function test_el_agente_del_sobre_se_trunca_a_512(): void
    {
        $sobre = $this->preparador->preparar(
            accion: new AccionDePruebaPreparador('banca.updated'),
            entrada: new SobreEventoAuditoria(
                action: new AccionDePruebaPreparador('banca.updated'),
                userAgent: str_repeat('a', 600),
            ),
            actor: new ActorResuelto('user'),
        );

        $this->assertSame(512, mb_strlen((string) $sobre->aFila()['user_agent']));
    }

    public function test_la_etiqueta_del_actor_se_trunca_a_191(): void
    {
        $sobre = $this->preparador->preparar(
            accion: new AccionDePruebaPreparador('banca.updated'),
            entrada: new SobreEventoAuditoria(new AccionDePruebaPreparador('banca.updated')),
            actor: new ActorResuelto('system', null, str_repeat('l', 300), []),
        );

        $this->assertSame(191, mb_strlen((string) $sobre->aFila()['actor_label']));
    }
}
