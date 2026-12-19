<?php

namespace App\Audit;

use Lotto\Kernel\Auditoria\Domain\AccionAuditoria;
use Lotto\Kernel\Auditoria\Domain\SobreEventoAuditoria;
use Lotto\Kernel\Auditoria\Ports\PuertoGrabacionAuditoria;

/**
 * Implementación de la app del puerto de grabación del kernel.
 *
 * Es una fachada sobre `AuditRecorder`: no normaliza, no redacta, no hashea,
 * no abre transacciones y nunca escribe en `audit_events` por su cuenta.
 */
final class AdaptadorPuertoGrabacion implements PuertoGrabacionAuditoria
{
    public function __construct(private readonly AuditRecorder $recorder) {}

    public function registrar(AccionAuditoria $accion, SobreEventoAuditoria $sobre): ?object
    {
        return $this->recorder->record($accion, $sobre);
    }

    public function registrarCritico(AccionAuditoria $accion, SobreEventoAuditoria $sobre): object
    {
        return $this->recorder->critical($accion, $sobre);
    }

    public function registrarCriticoPersistido(AccionAuditoria $accion, SobreEventoAuditoria $sobre): object
    {
        return $this->recorder->criticalPersisted($accion, $sobre);
    }

    public function registrarMejorEsfuerzo(AccionAuditoria $accion, SobreEventoAuditoria $sobre): ?object
    {
        return $this->recorder->bestEffort($accion, $sobre);
    }

    public function registrarLote(AccionAuditoria $accion, iterable $sobres): int
    {
        return $this->recorder->recordMany($accion, $sobres);
    }
}
