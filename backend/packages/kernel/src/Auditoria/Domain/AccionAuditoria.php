<?php

namespace Lotto\Kernel\Auditoria\Domain;

/**
 * Acción auditada declarada por el llamante.
 *
 * El sobre y el puerto solo necesitan el valor versionado (`dominio.verbo`) y
 * su dominio; los metadatos (prioridad, política de motivo, tipo de entidad,
 * motivo automático) salen del catálogo, que es la única fuente.
 */
interface AccionAuditoria
{
    public function valor(): string;

    public function dominio(): string;
}
