<?php

namespace Lotto\Kernel\Auditoria\Domain;

/**
 * Tipos de actor propios del dominio de auditoría.
 */
enum ActorAuditoria: string implements TipoActorAuditoria
{
    case Usuario = 'user';
    case Sistema = 'system';
    case Dispositivo = 'device';

    public function valor(): string
    {
        return $this->value;
    }
}
