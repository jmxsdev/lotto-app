<?php

namespace Lotto\Kernel\Auditoria\Domain;

/**
 * Tipo de actor de un evento de auditoría.
 *
 * Contrato mínimo: el sobre solo necesita el valor persistido en `actor_type`.
 */
interface TipoActorAuditoria
{
    public function valor(): string;
}
