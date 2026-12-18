<?php

namespace Lotto\KernelLaravel\Auditoria;

use App\Audit\AuditAction;
use App\Audit\AuditEventData;
use App\Audit\AuditRecorder;
use App\Models\AuditEvent;

/**
 * Adaptador de escritura de la auditoría.
 *
 * Fachada fina sobre el recorder de la app: delega `record`, `critical`,
 * `bestEffort` y `recordMany` sin normalizar, redactar, hashear ni abrir
 * transacciones propias. El fail-closed, la cadena de hash, la idempotencia por
 * `event_uuid` y la validación siguen siendo del recorder; el adaptador no
 * escribe nunca en `audit_events` por su cuenta.
 */
final class GrabadorEventosAuditoria
{
    public function __construct(private readonly AuditRecorder $recorder) {}

    /**
     * Registra un evento con la degradación que corresponda a su prioridad:
     * P0 fail-closed exige transacción activa; P1/P2 degradan con log.
     */
    public function registrar(AuditAction $accion, AuditEventData $datos): ?AuditEvent
    {
        return $this->recorder->record($accion, $datos);
    }

    /**
     * Registra un evento crítico: sin transacción activa lanza
     * `AuditWriteException` y la operación de negocio revierte.
     */
    public function registrarCritico(AuditAction $accion, AuditEventData $datos): AuditEvent
    {
        return $this->recorder->critical($accion, $datos);
    }

    /**
     * Registra un evento sin bloquear la operación de negocio: un fallo se
     * registra en el log y el método devuelve `null`.
     */
    public function registrarMejorEsfuerzo(AuditAction $accion, AuditEventData $datos): ?AuditEvent
    {
        return $this->recorder->bestEffort($accion, $datos);
    }

    /**
     * Registra un lote homogéneo. Los duplicados por `event_uuid` cuentan como
     * éxito; devuelve la cantidad de eventos aceptados.
     *
     * @param  iterable<AuditEventData>  $datos
     */
    public function registrarLote(AuditAction $accion, iterable $datos): int
    {
        return $this->recorder->recordMany($accion, $datos);
    }
}
