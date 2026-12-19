<?php

namespace App\Audit;

/**
 * Reason requirement for an audited action.
 *
 * - Required: destructive or access-changing operations; the caller must send
 *   a reason.
 * - Optional: sensitive but reversible operations; a reason may be sent.
 * - Automatic: the system derives the reason (auth failures, jobs, commands).
 *
 * The policy of each action lives in the audit catalogue, not here.
 */
enum ReasonPolicy: string
{
    case Required = 'required';
    case Optional = 'optional';
    case Automatic = 'automatic';

    public static function for(AuditAction $action): self
    {
        return self::from(
            CatalogoAccionesAuditoria::instancia()->politicaDe($action->value)->value,
        );
    }

    public function isRequired(): bool
    {
        return $this === self::Required;
    }

    public function isAutomatic(): bool
    {
        return $this === self::Automatic;
    }
}
