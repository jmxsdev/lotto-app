<?php

namespace Lotto\Kernel\Auditoria\Ports;

use Lotto\Kernel\Auditoria\Domain\AccionAuditoria;
use Lotto\Kernel\Auditoria\Domain\SobreEventoAuditoria;

/**
 * Puerto de grabación de eventos de auditoría.
 *
 * Declara las vías de escritura que una aplicación necesita: la degradación
 * según prioridad, la vía crítica que exige transacción de negocio, la vía
 * crítica con persistencia comprobada, la vía de mejor esfuerzo y el lote
 * homogéneo.
 *
 * El puerto no abre transacciones, no hashea, no redacta ni resuelve actores:
 * las reglas del sobre ya vienen aplicadas. La fila persistida se devuelve como
 * objeto opaco porque su forma es de la aplicación.
 */
interface PuertoGrabacionAuditoria
{
    public function registrar(AccionAuditoria $accion, SobreEventoAuditoria $sobre): ?object;

    public function registrarCritico(AccionAuditoria $accion, SobreEventoAuditoria $sobre): object;

    public function registrarCriticoPersistido(AccionAuditoria $accion, SobreEventoAuditoria $sobre): object;

    public function registrarMejorEsfuerzo(AccionAuditoria $accion, SobreEventoAuditoria $sobre): ?object;

    /**
     * @param  iterable<SobreEventoAuditoria>  $sobres
     */
    public function registrarLote(AccionAuditoria $accion, iterable $sobres): int;
}
