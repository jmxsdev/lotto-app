<?php

namespace App\Audit;

use DateTimeImmutable;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use Lotto\Kernel\Auditoria\Domain\Excepcion\CodigoMotivoDesconocido;
use Lotto\Kernel\Auditoria\Domain\SobreEventoAuditoria;

/**
 * Immutable value object for a single audit event.
 *
 * It is the audit envelope of the kernel domain with the app's construction
 * surface: it only normalizes and transports data. Persistence, actor
 * resolution and PII redaction belong to the recorder layer.
 */
final readonly class AuditEventData extends SobreEventoAuditoria
{
    public const SCHEMA_VERSION = self::VERSION_ESQUEMA;

    public const REASON_TEXT_MAX = self::TEXTO_MOTIVO_MAX;

    public function __construct(
        AuditAction $action,
        ?string $eventUuid = null,
        int $schemaVersion = self::SCHEMA_VERSION,
        ?DateTimeImmutable $occurredAt = null,
        AuditActorType $actorType = AuditActorType::User,
        ?int $actorId = null,
        ?string $actorLabel = null,
        ?array $actorRoles = null,
        ?string $entityType = null,
        int|string|null $entityId = null,
        ?AuditScope $scope = null,
        ?array $before = null,
        ?array $after = null,
        array $context = [],
        ?string $reasonCode = null,
        ?string $reasonText = null,
        ?string $ip = null,
        ?string $userAgent = null,
        ?string $requestId = null,
        ?string $jobId = null,
        ?string $hash = null,
        ?string $prevHash = null,
    ) {
        try {
            parent::__construct(
                action: $action,
                eventUuid: $eventUuid,
                schemaVersion: $schemaVersion,
                occurredAt: $occurredAt,
                actorType: $actorType,
                actorId: $actorId,
                actorLabel: $actorLabel,
                actorRoles: $actorRoles,
                entityType: $entityType,
                entityId: $entityId,
                scope: $scope,
                before: $before,
                after: $after,
                context: $context,
                reasonCode: $reasonCode,
                reasonText: $reasonText,
                ip: $ip,
                userAgent: $userAgent,
                requestId: $requestId,
                jobId: $jobId,
                hash: $hash,
                prevHash: $prevHash,
            );
        } catch (CodigoMotivoDesconocido $exception) {
            // The kernel envelope validates the reason code; app callers keep
            // seeing the plain argument exception, with the same message and
            // without the kernel exception chained behind it.
            throw new InvalidArgumentException($exception->getMessage());
        }
    }

    /**
     * Build event data from an Eloquent model.
     *
     * Create events never carry `before`; delete-style events (`.deleted` and
     * `.limit_deleted`) never carry `after`.
     */
    public static function forModel(
        Model $model,
        AuditAction $action,
        ?array $before = null,
        ?array $after = null,
        array $context = [],
    ): self {
        if (str_ends_with($action->value, '.created')) {
            $before = null;
        }

        if (str_ends_with($action->value, 'deleted')) {
            $after = null;
        }

        $key = $model->getKey();

        return new self(
            action: $action,
            actorType: AuditActorType::User,
            entityType: $action->entityType(),
            entityId: is_int($key) || is_string($key) ? $key : null,
            before: $before,
            after: $after,
            context: $context,
        );
    }

    public function withReason(?AuditReason $code, ?string $text): self
    {
        return new self(
            action: $this->action,
            eventUuid: $this->eventUuid,
            schemaVersion: $this->schemaVersion,
            occurredAt: $this->occurredAt,
            actorType: $this->actorType,
            actorId: $this->actorId,
            actorLabel: $this->actorLabel,
            actorRoles: $this->actorRoles,
            entityType: $this->entityType,
            entityId: $this->entityId,
            scope: $this->scope,
            before: $this->before,
            after: $this->after,
            context: $this->context,
            reasonCode: $code?->value,
            reasonText: $text,
            ip: $this->ip,
            userAgent: $this->userAgent,
            requestId: $this->requestId,
            jobId: $this->jobId,
            hash: $this->hash,
            prevHash: $this->prevHash,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toRow(): array
    {
        return $this->aFila();
    }
}
