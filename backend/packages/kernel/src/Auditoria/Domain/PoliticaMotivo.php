<?php

namespace Lotto\Kernel\Auditoria\Domain;

/**
 * Exigencia de motivo para una acción auditada.
 *
 * - Requerido: operaciones destructivas o de acceso; el llamante debe enviar
 *   motivo.
 * - Opcional: operaciones sensibles pero reversibles; el motivo puede enviarse.
 * - Automático: el sistema deriva el motivo (fallos de autenticación, jobs,
 *   comandos).
 */
enum PoliticaMotivo: string
{
    case Requerido = 'required';
    case Opcional = 'optional';
    case Automatico = 'automatic';

    public function esRequerida(): bool
    {
        return $this === self::Requerido;
    }

    public function esAutomatica(): bool
    {
        return $this === self::Automatico;
    }
}
