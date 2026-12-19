<?php

namespace App\Audit;

use Lotto\Kernel\Auditoria\Domain\AccionCatalogo;
use Lotto\Kernel\Auditoria\Domain\CodigoMotivo;
use Lotto\Kernel\Auditoria\Domain\PoliticaMotivo;
use Lotto\Kernel\Auditoria\Domain\PrioridadAuditoria;

/**
 * Acciones auditables propias de lotto-app: las que no pertenecen a la base
 * compartida del kernel (tasas de cambio, comisiones, pagos, tickets,
 * apuestas, sorteos, publicación de releases y backfill).
 *
 * Usan el mismo sobre y las mismas reglas que las acciones base; solo viven
 * acá porque su dominio es de esta aplicación.
 */
final class CatalogoAccionesPropias
{
    /**
     * @return array<int, AccionCatalogo>
     */
    public static function entradas(): array
    {
        return [
            new AccionCatalogo(
                accion: 'exchange_rate.created',
                prioridad: PrioridadAuditoria::P0,
                politicaMotivo: PoliticaMotivo::Opcional,
                tipoEntidad: 'exchange_rate',
            ),
            new AccionCatalogo(
                accion: 'exchange_rate.updated',
                prioridad: PrioridadAuditoria::P0,
                politicaMotivo: PoliticaMotivo::Opcional,
                tipoEntidad: 'exchange_rate',
            ),
            new AccionCatalogo(
                accion: 'exchange_rate.activated',
                prioridad: PrioridadAuditoria::P0,
                politicaMotivo: PoliticaMotivo::Opcional,
                tipoEntidad: 'exchange_rate',
            ),
            new AccionCatalogo(
                accion: 'commission_defaults.updated',
                prioridad: PrioridadAuditoria::P0,
                politicaMotivo: PoliticaMotivo::Opcional,
                tipoEntidad: 'configuracion',
            ),
            new AccionCatalogo(
                accion: 'pago.prize_paid',
                prioridad: PrioridadAuditoria::P0,
                politicaMotivo: PoliticaMotivo::Opcional,
                tipoEntidad: 'pago',
            ),
            new AccionCatalogo(
                accion: 'ticket.voided',
                prioridad: PrioridadAuditoria::P0,
                politicaMotivo: PoliticaMotivo::Requerido,
                tipoEntidad: 'ticket',
            ),
            new AccionCatalogo(
                accion: 'bet.voided',
                prioridad: PrioridadAuditoria::P0,
                politicaMotivo: PoliticaMotivo::Requerido,
                tipoEntidad: 'apuesta',
            ),
            new AccionCatalogo(
                accion: 'draw.scrape_requested',
                prioridad: PrioridadAuditoria::P1,
                politicaMotivo: PoliticaMotivo::Opcional,
                tipoEntidad: 'resultado',
            ),
            new AccionCatalogo(
                accion: 'draw.scrape_all_requested',
                prioridad: PrioridadAuditoria::P1,
                politicaMotivo: PoliticaMotivo::Opcional,
                tipoEntidad: 'resultado',
            ),
            new AccionCatalogo(
                accion: 'draw.result_corrected',
                prioridad: PrioridadAuditoria::P0,
                politicaMotivo: PoliticaMotivo::Requerido,
                tipoEntidad: 'resultado',
            ),
            new AccionCatalogo(
                accion: 'release.published',
                prioridad: PrioridadAuditoria::P1,
                politicaMotivo: PoliticaMotivo::Requerido,
                tipoEntidad: 'release',
            ),
            new AccionCatalogo(
                accion: 'exchange_rate.scraped',
                prioridad: PrioridadAuditoria::P0,
                politicaMotivo: PoliticaMotivo::Automatico,
                tipoEntidad: 'exchange_rate',
                motivoAutomatico: CodigoMotivo::NoEspecificado,
            ),
            new AccionCatalogo(
                accion: 'draw.result_ingested',
                prioridad: PrioridadAuditoria::P1,
                politicaMotivo: PoliticaMotivo::Automatico,
                tipoEntidad: 'resultado',
                motivoAutomatico: CodigoMotivo::NoEspecificado,
            ),
            new AccionCatalogo(
                accion: 'draw.settlement_completed',
                prioridad: PrioridadAuditoria::P1,
                politicaMotivo: PoliticaMotivo::Automatico,
                tipoEntidad: 'resultado',
                motivoAutomatico: CodigoMotivo::NoEspecificado,
            ),
            new AccionCatalogo(
                accion: 'ticket.expired',
                prioridad: PrioridadAuditoria::P0,
                politicaMotivo: PoliticaMotivo::Automatico,
                tipoEntidad: 'ticket',
                motivoAutomatico: CodigoMotivo::NoEspecificado,
            ),
            new AccionCatalogo(
                accion: 'bet.expired',
                prioridad: PrioridadAuditoria::P0,
                politicaMotivo: PoliticaMotivo::Automatico,
                tipoEntidad: 'apuesta',
                motivoAutomatico: CodigoMotivo::NoEspecificado,
            ),
            new AccionCatalogo(
                accion: 'pago.legacy_reconciled',
                prioridad: PrioridadAuditoria::P1,
                politicaMotivo: PoliticaMotivo::Automatico,
                tipoEntidad: 'pago',
                motivoAutomatico: CodigoMotivo::NoEspecificado,
            ),
            new AccionCatalogo(
                accion: 'backfill.completed',
                prioridad: PrioridadAuditoria::P2,
                politicaMotivo: PoliticaMotivo::Automatico,
                tipoEntidad: 'audit',
                motivoAutomatico: CodigoMotivo::NoEspecificado,
            ),
        ];
    }
}
