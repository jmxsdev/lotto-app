<?php

namespace Lotto\KernelLaravel\Auditoria;

use Lotto\Kernel\Auditoria\Domain\AccionAuditoria;
use Lotto\Kernel\Auditoria\Domain\SobreEventoAuditoria;
use Lotto\Kernel\Auditoria\Ports\PuertoGrabacionAuditoria;

/**
 * Adaptador de escritura de la auditoría.
 *
 * Implementa el puerto de grabación del kernel y delega en la implementación
 * que la app enlaza en el contenedor: no normaliza, redacta, hashea ni abre
 * transacciones propias. El fail-closed, la cadena de hash, la idempotencia
 * por `event_uuid` y la validación siguen siendo del recorder; el adaptador no
 * escribe nunca en `audit_events` por su cuenta.
 */
final class GrabadorEventosAuditoria implements PuertoGrabacionAuditoria
{
    public function __construct(private readonly PuertoGrabacionAuditoria $puerto) {}

    /**
     * Registra un evento con la degradación que corresponda a su prioridad:
     * P0 fail-closed exige transacción activa; P1/P2 degradan con log.
     */
    public function registrar(AccionAuditoria $accion, SobreEventoAuditoria $sobre): ?object
    {
        return $this->puerto->registrar($accion, $sobre);
    }

    /**
     * Registra un evento crítico: sin transacción activa la escritura falla y
     * la operación de negocio revierte.
     */
    public function registrarCritico(AccionAuditoria $accion, SobreEventoAuditoria $sobre): object
    {
        return $this->puerto->registrarCritico($accion, $sobre);
    }

    /**
     * Registra un evento crítico y exige que la fila haya quedado escrita:
     * una auditoría deshabilitada también es un fallo.
     */
    public function registrarCriticoPersistido(AccionAuditoria $accion, SobreEventoAuditoria $sobre): object
    {
        return $this->puerto->registrarCriticoPersistido($accion, $sobre);
    }

    /**
     * Registra un evento sin bloquear la operación de negocio: un fallo se
     * registra en el log y el método devuelve `null`.
     */
    public function registrarMejorEsfuerzo(AccionAuditoria $accion, SobreEventoAuditoria $sobre): ?object
    {
        return $this->puerto->registrarMejorEsfuerzo($accion, $sobre);
    }

    /**
     * Registra un lote homogéneo. Los duplicados por `event_uuid` cuentan como
     * éxito; devuelve la cantidad de eventos aceptados.
     *
     * @param  iterable<SobreEventoAuditoria>  $sobres
     */
    public function registrarLote(AccionAuditoria $accion, iterable $sobres): int
    {
        return $this->puerto->registrarLote($accion, $sobres);
    }
}
