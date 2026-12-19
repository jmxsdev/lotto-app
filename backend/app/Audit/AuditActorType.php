<?php

namespace App\Audit;

use Lotto\Kernel\Auditoria\Domain\TipoActor;

/**
 * Tipos de actor que la app persiste en `audit_events.actor_type`.
 */
enum AuditActorType: string implements TipoActor
{
    case User = 'user';
    case System = 'system';
    case Device = 'device';

    public function valor(): string
    {
        return $this->value;
    }
}
