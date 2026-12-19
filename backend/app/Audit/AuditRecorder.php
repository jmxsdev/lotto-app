<?php

namespace App\Audit;

use App\Exceptions\AuditValidationException;
use App\Exceptions\AuditWriteException;
use App\Models\AuditEvent;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Lotto\Kernel\Auditoria\Application\PreparadorEventoAuditoria;
use Lotto\Kernel\Auditoria\Domain\AccionAuditoria;
use Lotto\Kernel\Auditoria\Domain\ActorResuelto;
use Lotto\Kernel\Auditoria\Domain\Excepcion\AccionFueraDelCatalogo;
use Lotto\Kernel\Auditoria\Domain\Excepcion\EventoInvalido;
use Lotto\Kernel\Auditoria\Domain\Excepcion\TipoEntidadNoDefinido;
use Lotto\Kernel\Auditoria\Domain\SobreEventoAuditoria;
use Throwable;
use UnhandledMatchError;

/**
 * Single write path for the audit trail: normalize, validate, redact, persist.
 * P0 fail-closed writes require a transaction; P1/P2 degrade with a log entry.
 * When `audit.enabled=false`, writes are no-ops; `critical()` returns a detached
 * unsaved event to satisfy its non-null contract.
 *
 * Normalization, validation and redaction belong to the audit domain of the
 * kernel; this class resolves the actor and the request context, persists and
 * owns the fail-closed policy of the app.
 */
class AuditRecorder
{
    private ?PreparadorEventoAuditoria $preparador = null;

    public function __construct(
        private AuditContext $context,
        private AuditRedactor $redactor,
        private AuditScopeResolver $scopeResolver,
        private AuditChainHasher $chain,
    ) {}

    public function record(AccionAuditoria $action, SobreEventoAuditoria $data): ?AuditEvent
    {
        if (! $this->enabled()) {
            return null;
        }

        $this->assertActionMatches($action, $data);
        $this->assertActionInCatalogue($action);

        return $this->shouldFailClosed($action)
            ? $this->critical($action, $data)
            : $this->bestEffort($action, $data);
    }

    public function critical(AccionAuditoria $action, SobreEventoAuditoria $data): AuditEvent
    {
        if (! $this->enabled()) {
            return new AuditEvent;
        }

        $this->assertActionMatches($action, $data);
        $this->assertActionInCatalogue($action);

        if (DB::transactionLevel() <= 0) {
            throw new AuditWriteException('Audit critical writes require an active transaction.');
        }

        try {
            return $this->persist($this->buildRow($action, $data));
        } catch (AuditValidationException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw new AuditWriteException('Unable to persist the audit event.', 0, $exception);
        }
    }

    /**
     * Critical write whose row must exist before the business transaction can
     * commit.
     *
     * `critical()` already aborts when the insert fails; this also rejects an
     * event that came back without a persisted row (audit capture disabled),
     * so a mutation can never commit without its evidence. Callers must run it
     * inside the transaction of the mutation they are auditing.
     *
     * @throws AuditWriteException
     */
    public function criticalPersisted(AccionAuditoria $action, SobreEventoAuditoria $data): AuditEvent
    {
        $event = $this->critical($action, $data);

        $persistido = $event->exists
            && $event->getKey() !== null
            && AuditEvent::query()->whereKey($event->getKey())->exists();

        if (! $persistido) {
            throw new AuditWriteException('El evento de auditoría no quedó persistido.');
        }

        return $event;
    }

    public function bestEffort(AccionAuditoria $action, SobreEventoAuditoria $data): ?AuditEvent
    {
        if (! $this->enabled()) {
            return null;
        }

        try {
            $row = $this->buildRow($action, $data);

            return $this->hashChainEnabled()
                ? DB::transaction(fn (): AuditEvent => $this->persistWithChain($row))
                : $this->persist($row);
        } catch (Throwable $exception) {
            $this->logFailure($exception);

            return null;
        }
    }

    /**
     * Validate and insert a homogeneous batch. Duplicates by `event_uuid` are
     * success. Returns the rows accepted after validation (existing UUIDs are
     * still counted). Returns 0 when disabled or when a best-effort batch fails.
     */
    public function recordMany(AccionAuditoria $action, iterable $data): int
    {
        if (! $this->enabled()) {
            return 0;
        }

        $rows = [];

        foreach ($data as $item) {
            if (! $item instanceof SobreEventoAuditoria) {
                throw AuditValidationException::forField('data', 'Cada evento debe ser una instancia de AuditEventData.');
            }

            $rows[] = $this->buildRow($action, $item);
        }

        if ($rows === []) {
            return 0;
        }

        $failClosed = $this->shouldFailClosed($action);
        $chunk = max(1, (int) config('audit.export.chunk', 500));

        try {
            DB::transaction(function () use ($rows, $chunk): void {
                if ($this->hashChainEnabled()) {
                    foreach ($rows as $row) {
                        $this->persistWithChain($row);
                    }

                    return;
                }

                foreach (array_chunk($rows, $chunk) as $batch) {
                    DB::table('audit_events')->insertOrIgnore(
                        array_map(fn (array $row): array => $this->encodeForInsert($row), $batch),
                    );
                }
            });
        } catch (Throwable $exception) {
            if ($failClosed) {
                throw new AuditWriteException('Unable to persist the audit batch.', 0, $exception);
            }

            $this->logFailure($exception);

            return 0;
        }

        return count($rows);
    }

    /**
     * @return array<string, mixed>
     */
    private function buildRow(AccionAuditoria $action, SobreEventoAuditoria $data): array
    {
        $this->assertActionMatches($action, $data);

        try {
            return $this->preparador()->preparar(
                accion: $action,
                entrada: $data,
                actor: $this->resolveActor($data),
                contextoAdicional: $this->context->toContext(),
                ip: $data->ip ?? $this->context->ip(),
                agenteUsuario: $data->userAgent ?? $this->context->userAgent(),
            )->aFila();
        } catch (EventoInvalido $exception) {
            throw AuditValidationException::forField($exception->campo(), $exception->mensaje());
        } catch (AccionFueraDelCatalogo $exception) {
            throw AuditValidationException::forField('action', $exception->getMessage());
        } catch (TipoEntidadNoDefinido) {
            throw new UnhandledMatchError('Unhandled match case of type '.AuditAction::class);
        }
    }

    private function preparador(): PreparadorEventoAuditoria
    {
        return $this->preparador ??= new PreparadorEventoAuditoria(
            CatalogoAccionesAuditoria::instancia(),
            $this->redactor,
        );
    }

    private function resolveActor(SobreEventoAuditoria $data): ActorResuelto
    {
        $explicit = $data->actorId !== null
            || $data->actorLabel !== null
            || $data->actorRoles !== null
            || $data->actorType->valor() !== AuditActorType::User->value;

        if ($explicit) {
            return new ActorResuelto(
                tipo: $data->actorType->valor(),
                id: $data->actorId,
                etiqueta: $data->actorLabel,
                roles: $data->actorRoles ?? [],
            );
        }

        $system = $this->context->system();

        if ($system !== null) {
            $source = $this->context->source() ?? 'job';
            $job = $this->context->jobId();
            $label = $system['label'] ?? ($job !== null && $job !== '' ? "system:{$source}:{$job}" : "system:{$source}");

            return new ActorResuelto(
                tipo: AuditActorType::System->value,
                id: null,
                etiqueta: $label,
                roles: $system['roles'] ?? [],
            );
        }

        $actor = $this->context->actor() ?? [];

        return new ActorResuelto(
            tipo: (string) ($actor['type'] ?? AuditActorType::User->value),
            id: $actor['id'] ?? null,
            etiqueta: $actor['label'] ?? null,
            roles: $actor['roles'] ?? [],
        );
    }

    private function persist(array $row): AuditEvent
    {
        if ($this->hashChainEnabled()) {
            return $this->persistWithChain($row);
        }

        $row['hash'] = null;
        $row['prev_hash'] = null;

        return $this->insertOne($row);
    }

    private function persistWithChain(array $row): AuditEvent
    {
        if ($existing = $this->findByUuid((string) $row['event_uuid'])) {
            return $existing;
        }

        $state = DB::table('audit_chain_state')->where('id', 1)->lockForUpdate()->first();
        $prevHash = $state?->last_hash;
        $payload = $row;
        unset($payload['hash'], $payload['prev_hash']);

        $hash = $this->chain->hash($prevHash, $payload);
        $row['prev_hash'] = $prevHash;
        $row['hash'] = $hash;

        $event = $this->insertOne($row);

        if ($event->hash === $hash) {
            DB::table('audit_chain_state')->where('id', 1)->update([
                'last_event_id' => $event->getKey(),
                'last_hash' => $hash,
                'updated_at' => now(),
            ]);
        }

        return $event;
    }

    private function insertOne(array $row): AuditEvent
    {
        try {
            // En PostgreSQL una violación de unicidad aborta la transacción en
            // curso: el punto de control deja la transacción utilizable para
            // resolver la idempotencia por `event_uuid`.
            return DB::transaction(fn (): AuditEvent => AuditEvent::create($row));
        } catch (Throwable $exception) {
            if ($this->isUniqueViolation($exception) && ($existing = $this->findByUuid((string) $row['event_uuid']))) {
                return $existing;
            }

            throw $exception;
        }
    }

    private function findByUuid(string $eventUuid): ?AuditEvent
    {
        return AuditEvent::query()->where('event_uuid', $eventUuid)->first();
    }

    private function isUniqueViolation(Throwable $exception): bool
    {
        if (! $exception instanceof QueryException) {
            return false;
        }

        $codigo = (string) ($exception->errorInfo[0] ?? '');
        $mensaje = $exception->getMessage();

        return (int) ($exception->errorInfo[1] ?? 0) === 1062
            || $codigo === '23505'
            || str_contains($mensaje, 'Duplicate entry')
            || str_contains($mensaje, 'UNIQUE constraint failed')
            || str_contains($mensaje, 'duplicate key value violates unique constraint');
    }

    private function encodeForInsert(array $row): array
    {
        foreach (['actor_roles', 'before', 'after', 'context'] as $column) {
            if ($row[$column] !== null) {
                $row[$column] = json_encode(
                    $row[$column],
                    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
                );
            }
        }

        return $row;
    }

    private function assertActionMatches(AccionAuditoria $action, SobreEventoAuditoria $data): void
    {
        if ($action->valor() !== $data->action->valor()) {
            throw AuditValidationException::forField('action', 'La acción del evento no coincide.');
        }
    }

    private function assertActionInCatalogue(AccionAuditoria $action): void
    {
        try {
            CatalogoAccionesAuditoria::instancia()->obtener($action->valor());
        } catch (AccionFueraDelCatalogo $exception) {
            throw AuditValidationException::forField('action', $exception->getMessage());
        }
    }

    private function enabled(): bool
    {
        return (bool) config('audit.enabled', true);
    }

    private function hashChainEnabled(): bool
    {
        return (bool) config('audit.hash_chain', false);
    }

    private function shouldFailClosed(AccionAuditoria $action): bool
    {
        if (! (bool) config('audit.fail_closed', true)) {
            return false;
        }

        if (! CatalogoAccionesAuditoria::instancia()->prioridadDe($action->valor())->esFailClosed()) {
            return false;
        }

        $domains = array_map(
            static fn (mixed $domain): string => strtolower(trim((string) $domain)),
            (array) config('audit.fail_closed_domains', []),
        );

        return in_array('*', $domains, true) || in_array($action->dominio(), $domains, true);
    }

    private function logFailure(Throwable $exception): void
    {
        Log::error('Audit event write failed.', ['exception' => $exception::class]);
    }
}
