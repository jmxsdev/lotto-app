<?php

namespace Lotto\Kernel\Auditoria\Domain;

use DateTimeImmutable;
use DateTimeZone;
use Lotto\Kernel\Auditoria\Domain\Excepcion\CodigoMotivoDesconocido;

/**
 * Sobre inmutable de un evento de auditoría.
 *
 * Solo normaliza y transporta: la persistencia, la resolución del actor y la
 * redacción pertenecen a otras capas. Cada campo tiene una columna destino en
 * `audit_events`; `aFila()` las expone en el orden de la tabla.
 *
 * Las propiedades replican los nombres de las columnas porque ese es el
 * contrato observable del sobre.
 */
readonly class SobreEventoAuditoria
{
    public const VERSION_ESQUEMA = 1;

    public const TEXTO_MOTIVO_MAX = 500;

    public string $eventUuid;

    public DateTimeImmutable $occurredAt;

    public ?string $reasonCode;

    public ?string $reasonText;

    public function __construct(
        public AccionAuditoria $action,
        ?string $eventUuid = null,
        public int $schemaVersion = self::VERSION_ESQUEMA,
        ?DateTimeImmutable $occurredAt = null,
        public TipoActorAuditoria $actorType = ActorAuditoria::Usuario,
        public ?int $actorId = null,
        public ?string $actorLabel = null,
        public ?array $actorRoles = null,
        public ?string $entityType = null,
        public int|string|null $entityId = null,
        public ?AlcanceEventoAuditoria $scope = null,
        public ?array $before = null,
        public ?array $after = null,
        public array $context = [],
        ?string $reasonCode = null,
        ?string $reasonText = null,
        public ?string $ip = null,
        public ?string $userAgent = null,
        public ?string $requestId = null,
        public ?string $jobId = null,
        public ?string $hash = null,
        public ?string $prevHash = null,
    ) {
        $zona = new DateTimeZone('UTC');

        $this->eventUuid = $eventUuid ?? self::nuevoUuid();
        $this->occurredAt = ($occurredAt ?? new DateTimeImmutable('now', $zona))->setTimezone($zona);
        $this->reasonCode = self::normalizarCodigoMotivo($reasonCode);
        $this->reasonText = self::normalizarTextoMotivo($reasonText);
    }

    /**
     * @return array<string, mixed>
     */
    public function aFila(): array
    {
        return [
            'event_uuid' => $this->eventUuid,
            'schema_version' => $this->schemaVersion,
            'occurred_at' => $this->occurredAt->format('Y-m-d H:i:s'),
            'actor_type' => $this->actorType->valor(),
            'actor_id' => $this->actorId,
            'actor_label' => $this->actorLabel,
            'actor_roles' => $this->actorRoles,
            'action' => $this->action->valor(),
            'entity_type' => $this->entityType,
            'entity_id' => $this->entityId,
            'banca_id' => $this->scope?->bancaId,
            'grupo_id' => $this->scope?->grupoId,
            'agencia_id' => $this->scope?->agenciaId,
            'taquilla_id' => $this->scope?->taquillaId,
            'before' => $this->before,
            'after' => $this->after,
            'context' => $this->context === [] ? null : $this->context,
            'reason_code' => $this->reasonCode,
            'reason_text' => $this->reasonText,
            'ip' => $this->ip,
            'user_agent' => $this->userAgent,
            'request_id' => $this->requestId,
            'job_id' => $this->jobId,
            'hash' => $this->hash,
            'prev_hash' => $this->prevHash,
        ];
    }

    private static function normalizarCodigoMotivo(?string $codigo): ?string
    {
        if ($codigo === null) {
            return null;
        }

        $codigo = trim($codigo);

        if ($codigo === '') {
            return null;
        }

        if (CodigoMotivo::tryFrom($codigo) === null) {
            throw new CodigoMotivoDesconocido("Unknown audit reason code [{$codigo}].");
        }

        return $codigo;
    }

    private static function normalizarTextoMotivo(?string $texto): ?string
    {
        if ($texto === null) {
            return null;
        }

        $texto = trim($texto);

        if ($texto === '') {
            return null;
        }

        return mb_substr($texto, 0, self::TEXTO_MOTIVO_MAX);
    }

    private static function nuevoUuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0F) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3F) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
