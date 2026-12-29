<?php

namespace Lotto\Kernel\Tests\Auditoria;

use DateTimeImmutable;
use DateTimeZone;
use Lotto\Kernel\Auditoria\Domain\AccionAuditoria;
use Lotto\Kernel\Auditoria\Domain\ActorAuditoria;
use Lotto\Kernel\Auditoria\Domain\AlcanceEventoAuditoria;
use Lotto\Kernel\Auditoria\Domain\Excepcion\CodigoMotivoDesconocido;
use Lotto\Kernel\Auditoria\Domain\SobreEventoAuditoria;
use PHPUnit\Framework\TestCase;

/**
 * Acción declarada por un llamante: el sobre solo necesita su valor y su
 * dominio; los metadatos salen del catálogo.
 */
final class AccionDeclaradaDePrueba implements AccionAuditoria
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

final class SobreEventoAuditoriaTest extends TestCase
{
    public function test_genera_event_uuid_v4_cuando_no_se_entrega(): void
    {
        $sobre = new SobreEventoAuditoria(new AccionDeclaradaDePrueba('auth.logout'));

        $this->assertSame(36, strlen($sobre->eventUuid));
        $this->assertMatchesRegularExpression(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/',
            $sobre->eventUuid,
        );
    }

    public function test_occurred_at_se_normaliza_a_utc(): void
    {
        $sobre = new SobreEventoAuditoria(
            action: new AccionDeclaradaDePrueba('banca.updated'),
            occurredAt: new DateTimeImmutable('2026-11-05 10:30:00', new DateTimeZone('America/Caracas')),
        );

        $this->assertSame('UTC', $sobre->occurredAt->getTimezone()->getName());
        $this->assertSame('2026-11-05 14:30:00', $sobre->occurredAt->format('Y-m-d H:i:s'));
    }

    public function test_reason_code_solo_acepta_el_conjunto_cerrado(): void
    {
        $this->assertSame('data_correction', (new SobreEventoAuditoria(
            action: new AccionDeclaradaDePrueba('user.deleted'),
            reasonCode: '  data_correction  ',
        ))->reasonCode);

        $this->assertNull((new SobreEventoAuditoria(
            action: new AccionDeclaradaDePrueba('user.deleted'),
            reasonCode: '   ',
        ))->reasonCode);

        $this->expectException(CodigoMotivoDesconocido::class);
        $this->expectExceptionMessage('Unknown audit reason code [texto libre].');

        new SobreEventoAuditoria(
            action: new AccionDeclaradaDePrueba('user.deleted'),
            reasonCode: 'texto libre',
        );
    }

    public function test_reason_text_se_normaliza_y_se_trunca(): void
    {
        $vacio = new SobreEventoAuditoria(
            action: new AccionDeclaradaDePrueba('user.deleted'),
            reasonText: '   ',
        );

        $this->assertNull($vacio->reasonText);

        $largo = new SobreEventoAuditoria(
            action: new AccionDeclaradaDePrueba('user.deleted'),
            reasonText: '  '.str_repeat('x', 650).'  ',
        );

        $this->assertSame(500, mb_strlen($largo->reasonText));
    }

    public function test_a_fila_expone_las_columnas_en_el_orden_de_la_tabla(): void
    {
        $sobre = new SobreEventoAuditoria(
            action: new AccionDeclaradaDePrueba('banca.updated'),
            eventUuid: '00000000-0000-4000-8000-000000000001',
            occurredAt: new DateTimeImmutable('2026-11-05 15:04:05', new DateTimeZone('UTC')),
            actorType: ActorAuditoria::Usuario,
            actorId: 3,
            actorLabel: 'm***@test.com',
            actorRoles: ['master'],
            entityType: 'banca',
            entityId: 9,
            scope: new AlcanceEventoAuditoria(bancaId: 9, grupoId: 2),
            before: ['name' => 'Anterior'],
            after: ['name' => 'Nueva'],
            context: ['route' => 'api/v1/bancas/9'],
            reasonCode: 'data_correction',
            reasonText: 'Corrección',
            ip: '127.0.0.1',
            userAgent: 'phpunit',
            requestId: 'req-1',
        );

        $fila = $sobre->aFila();

        $this->assertSame([
            'event_uuid',
            'schema_version',
            'occurred_at',
            'actor_type',
            'actor_id',
            'actor_label',
            'actor_roles',
            'action',
            'entity_type',
            'entity_id',
            'banca_id',
            'grupo_id',
            'agencia_id',
            'taquilla_id',
            'before',
            'after',
            'context',
            'reason_code',
            'reason_text',
            'ip',
            'user_agent',
            'request_id',
            'job_id',
            'hash',
            'prev_hash',
        ], array_keys($fila));

        $this->assertSame('00000000-0000-4000-8000-000000000001', $fila['event_uuid']);
        $this->assertSame(1, $fila['schema_version']);
        $this->assertSame('2026-11-05 15:04:05', $fila['occurred_at']);
        $this->assertSame('user', $fila['actor_type']);
        $this->assertSame('banca.updated', $fila['action']);
        $this->assertSame(9, $fila['banca_id']);
        $this->assertSame(2, $fila['grupo_id']);
        $this->assertNull($fila['agencia_id']);
        $this->assertNull($fila['taquilla_id']);
        $this->assertSame(['name' => 'Anterior'], $fila['before']);
        $this->assertSame(['name' => 'Nueva'], $fila['after']);
        $this->assertSame(['route' => 'api/v1/bancas/9'], $fila['context']);
        $this->assertSame('data_correction', $fila['reason_code']);
        $this->assertNull($fila['job_id']);
        $this->assertNull($fila['hash']);
        $this->assertNull($fila['prev_hash']);
    }

    public function test_a_fila_deja_context_null_cuando_esta_vacio(): void
    {
        $fila = (new SobreEventoAuditoria(new AccionDeclaradaDePrueba('auth.logout')))->aFila();

        $this->assertNull($fila['context']);
        $this->assertNull($fila['banca_id']);
        $this->assertNull($fila['reason_code']);
        $this->assertNull($fila['reason_text']);
    }

    public function test_el_alcance_fusiona_conservando_los_valores_no_nulos(): void
    {
        $base = new AlcanceEventoAuditoria(bancaId: 1, agenciaId: 3);

        $fusionado = $base->fusionar(new AlcanceEventoAuditoria(grupoId: 2, taquillaId: 4));

        $this->assertSame([
            'banca_id' => 1,
            'grupo_id' => 2,
            'agencia_id' => 3,
            'taquilla_id' => 4,
        ], $fusionado->aArray());
        $this->assertFalse($fusionado->estaVacio());
        $this->assertTrue((new AlcanceEventoAuditoria)->estaVacio());

        $this->assertSame(1, $base->bancaId);
        $this->assertNull($base->grupoId);

        $this->assertSame(9, (new AlcanceEventoAuditoria(bancaId: 1, grupoId: 2))
            ->fusionar(new AlcanceEventoAuditoria(bancaId: 9, grupoId: null))
            ->bancaId);
    }
}
