<?php

namespace Lotto\Kernel\Auditoria\Domain;

/**
 * Prioridad de una acción auditada.
 *
 * P0 es la vía fail-closed: si la escritura de auditoría falla, la operación de
 * negocio no puede continuar.
 */
enum PrioridadAuditoria: string
{
    case P0 = 'P0';
    case P1 = 'P1';
    case P2 = 'P2';

    public function esFailClosed(): bool
    {
        return $this === self::P0;
    }
}
