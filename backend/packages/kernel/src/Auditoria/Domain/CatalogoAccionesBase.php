<?php

namespace Lotto\Kernel\Auditoria\Domain;

/**
 * Catálogo base de acciones auditables: las que comparten los módulos que ya
 * viven en el kernel (identidad, autorización, entidades, configuración,
 * clave operativa, participaciones, límites, juegos, cierre y la propia
 * auditoría).
 *
 * Cada aplicación agrega sus acciones propias con `CatalogoAcciones::con()`.
 * Los valores son API versionada: no se renombran ni se quitan.
 */
final class CatalogoAccionesBase
{
    /**
     * @return array<int, AccionCatalogo>
     */
    public static function entradas(): array
    {
        return [
            new AccionCatalogo(
                accion: 'auth.login_succeeded',
                prioridad: PrioridadAuditoria::P0,
                politicaMotivo: PoliticaMotivo::Opcional,
                tipoEntidad: null,
            ),
            new AccionCatalogo(
                accion: 'auth.login_failed',
                prioridad: PrioridadAuditoria::P0,
                politicaMotivo: PoliticaMotivo::Automatico,
                tipoEntidad: null,
                motivoAutomatico: CodigoMotivo::IncidenteSeguridad,
            ),
            new AccionCatalogo(
                accion: 'auth.logout',
                prioridad: PrioridadAuditoria::P0,
                politicaMotivo: PoliticaMotivo::Opcional,
                tipoEntidad: null,
            ),
            new AccionCatalogo(
                accion: 'auth.token_revoked',
                prioridad: PrioridadAuditoria::P1,
                politicaMotivo: PoliticaMotivo::Opcional,
                tipoEntidad: null,
            ),
            new AccionCatalogo(
                accion: 'user.password_reset_by_admin',
                prioridad: PrioridadAuditoria::P0,
                politicaMotivo: PoliticaMotivo::Requerido,
                tipoEntidad: 'user',
            ),
            new AccionCatalogo(
                accion: 'device.verification_failed',
                prioridad: PrioridadAuditoria::P1,
                politicaMotivo: PoliticaMotivo::Automatico,
                tipoEntidad: 'device',
                motivoAutomatico: CodigoMotivo::IncidenteSeguridad,
            ),
            new AccionCatalogo(
                accion: 'taquilla.activation_succeeded',
                prioridad: PrioridadAuditoria::P0,
                politicaMotivo: PoliticaMotivo::Opcional,
                tipoEntidad: 'taquilla',
            ),
            new AccionCatalogo(
                accion: 'taquilla.activation_failed',
                prioridad: PrioridadAuditoria::P0,
                politicaMotivo: PoliticaMotivo::Automatico,
                tipoEntidad: 'taquilla',
                motivoAutomatico: CodigoMotivo::ErrorOperativo,
            ),
            new AccionCatalogo(
                accion: 'taquilla.mac_reassigned',
                prioridad: PrioridadAuditoria::P0,
                politicaMotivo: PoliticaMotivo::Automatico,
                tipoEntidad: 'taquilla',
                motivoAutomatico: CodigoMotivo::IncidenteSeguridad,
            ),
            new AccionCatalogo(
                accion: 'clave_cierre.updated',
                prioridad: PrioridadAuditoria::P0,
                politicaMotivo: PoliticaMotivo::Opcional,
                tipoEntidad: 'configuracion',
            ),
            new AccionCatalogo(
                accion: 'user.created',
                prioridad: PrioridadAuditoria::P0,
                politicaMotivo: PoliticaMotivo::Opcional,
                tipoEntidad: 'user',
            ),
            new AccionCatalogo(
                accion: 'user.updated',
                prioridad: PrioridadAuditoria::P0,
                politicaMotivo: PoliticaMotivo::Opcional,
                tipoEntidad: 'user',
            ),
            new AccionCatalogo(
                accion: 'user.role_changed',
                prioridad: PrioridadAuditoria::P0,
                politicaMotivo: PoliticaMotivo::Requerido,
                tipoEntidad: 'user',
            ),
            new AccionCatalogo(
                accion: 'user.permissions_changed',
                prioridad: PrioridadAuditoria::P0,
                politicaMotivo: PoliticaMotivo::Requerido,
                tipoEntidad: 'user',
            ),
            new AccionCatalogo(
                accion: 'user.activated',
                prioridad: PrioridadAuditoria::P0,
                politicaMotivo: PoliticaMotivo::Opcional,
                tipoEntidad: 'user',
            ),
            new AccionCatalogo(
                accion: 'user.deactivated',
                prioridad: PrioridadAuditoria::P0,
                politicaMotivo: PoliticaMotivo::Requerido,
                tipoEntidad: 'user',
            ),
            new AccionCatalogo(
                accion: 'user.deleted',
                prioridad: PrioridadAuditoria::P0,
                politicaMotivo: PoliticaMotivo::Requerido,
                tipoEntidad: 'user',
            ),
            new AccionCatalogo(
                accion: 'banca.created',
                prioridad: PrioridadAuditoria::P1,
                politicaMotivo: PoliticaMotivo::Opcional,
                tipoEntidad: 'banca',
            ),
            new AccionCatalogo(
                accion: 'banca.updated',
                prioridad: PrioridadAuditoria::P1,
                politicaMotivo: PoliticaMotivo::Opcional,
                tipoEntidad: 'banca',
            ),
            new AccionCatalogo(
                accion: 'banca.toggled',
                prioridad: PrioridadAuditoria::P0,
                politicaMotivo: PoliticaMotivo::Requerido,
                tipoEntidad: 'banca',
            ),
            new AccionCatalogo(
                accion: 'banca.deleted',
                prioridad: PrioridadAuditoria::P0,
                politicaMotivo: PoliticaMotivo::Requerido,
                tipoEntidad: 'banca',
            ),
            new AccionCatalogo(
                accion: 'grupo.created',
                prioridad: PrioridadAuditoria::P1,
                politicaMotivo: PoliticaMotivo::Opcional,
                tipoEntidad: 'grupo',
            ),
            new AccionCatalogo(
                accion: 'grupo.updated',
                prioridad: PrioridadAuditoria::P1,
                politicaMotivo: PoliticaMotivo::Opcional,
                tipoEntidad: 'grupo',
            ),
            new AccionCatalogo(
                accion: 'grupo.toggled',
                prioridad: PrioridadAuditoria::P0,
                politicaMotivo: PoliticaMotivo::Requerido,
                tipoEntidad: 'grupo',
            ),
            new AccionCatalogo(
                accion: 'grupo.deleted',
                prioridad: PrioridadAuditoria::P0,
                politicaMotivo: PoliticaMotivo::Requerido,
                tipoEntidad: 'grupo',
            ),
            new AccionCatalogo(
                accion: 'grupo.banca_changed',
                prioridad: PrioridadAuditoria::P0,
                politicaMotivo: PoliticaMotivo::Requerido,
                tipoEntidad: 'grupo',
            ),
            new AccionCatalogo(
                accion: 'agencia.created',
                prioridad: PrioridadAuditoria::P1,
                politicaMotivo: PoliticaMotivo::Opcional,
                tipoEntidad: 'agencia',
            ),
            new AccionCatalogo(
                accion: 'agencia.updated',
                prioridad: PrioridadAuditoria::P1,
                politicaMotivo: PoliticaMotivo::Opcional,
                tipoEntidad: 'agencia',
            ),
            new AccionCatalogo(
                accion: 'agencia.toggled',
                prioridad: PrioridadAuditoria::P0,
                politicaMotivo: PoliticaMotivo::Requerido,
                tipoEntidad: 'agencia',
            ),
            new AccionCatalogo(
                accion: 'agencia.deleted',
                prioridad: PrioridadAuditoria::P0,
                politicaMotivo: PoliticaMotivo::Requerido,
                tipoEntidad: 'agencia',
            ),
            new AccionCatalogo(
                accion: 'agencia.banca_changed',
                prioridad: PrioridadAuditoria::P0,
                politicaMotivo: PoliticaMotivo::Requerido,
                tipoEntidad: 'agencia',
            ),
            new AccionCatalogo(
                accion: 'taquilla.created',
                prioridad: PrioridadAuditoria::P1,
                politicaMotivo: PoliticaMotivo::Opcional,
                tipoEntidad: 'taquilla',
            ),
            new AccionCatalogo(
                accion: 'taquilla.updated',
                prioridad: PrioridadAuditoria::P1,
                politicaMotivo: PoliticaMotivo::Opcional,
                tipoEntidad: 'taquilla',
            ),
            new AccionCatalogo(
                accion: 'taquilla.toggled',
                prioridad: PrioridadAuditoria::P0,
                politicaMotivo: PoliticaMotivo::Requerido,
                tipoEntidad: 'taquilla',
            ),
            new AccionCatalogo(
                accion: 'taquilla.deleted',
                prioridad: PrioridadAuditoria::P0,
                politicaMotivo: PoliticaMotivo::Requerido,
                tipoEntidad: 'taquilla',
            ),
            new AccionCatalogo(
                accion: 'taquilla.group_changed',
                prioridad: PrioridadAuditoria::P0,
                politicaMotivo: PoliticaMotivo::Requerido,
                tipoEntidad: 'taquilla',
            ),
            new AccionCatalogo(
                accion: 'cierre.created',
                prioridad: PrioridadAuditoria::P1,
                politicaMotivo: PoliticaMotivo::Opcional,
                tipoEntidad: 'cierre_caja',
            ),
            new AccionCatalogo(
                accion: 'cierre.reclosed',
                prioridad: PrioridadAuditoria::P0,
                politicaMotivo: PoliticaMotivo::Requerido,
                tipoEntidad: 'cierre_caja',
            ),
            new AccionCatalogo(
                accion: 'game.updated',
                prioridad: PrioridadAuditoria::P1,
                politicaMotivo: PoliticaMotivo::Opcional,
                tipoEntidad: 'juego',
            ),
            new AccionCatalogo(
                accion: 'game.toggled',
                prioridad: PrioridadAuditoria::P0,
                politicaMotivo: PoliticaMotivo::Opcional,
                tipoEntidad: 'juego',
            ),
            new AccionCatalogo(
                accion: 'game.prizes_updated',
                prioridad: PrioridadAuditoria::P0,
                politicaMotivo: PoliticaMotivo::Requerido,
                tipoEntidad: 'juego',
            ),
            new AccionCatalogo(
                accion: 'game.limits_updated',
                prioridad: PrioridadAuditoria::P0,
                politicaMotivo: PoliticaMotivo::Opcional,
                tipoEntidad: 'juego_limite',
            ),
            new AccionCatalogo(
                accion: 'game.limits_batch_updated',
                prioridad: PrioridadAuditoria::P1,
                politicaMotivo: PoliticaMotivo::Opcional,
                tipoEntidad: 'juego_limite',
            ),
            new AccionCatalogo(
                accion: 'game.limit_deleted',
                prioridad: PrioridadAuditoria::P1,
                politicaMotivo: PoliticaMotivo::Requerido,
                tipoEntidad: 'juego_limite',
            ),
            new AccionCatalogo(
                accion: 'config.bet_expiration_window_updated',
                prioridad: PrioridadAuditoria::P1,
                politicaMotivo: PoliticaMotivo::Opcional,
                tipoEntidad: 'configuracion',
            ),
            new AccionCatalogo(
                accion: 'entity.profile_updated',
                prioridad: PrioridadAuditoria::P1,
                politicaMotivo: PoliticaMotivo::Opcional,
                tipoEntidadDefinido: false,
            ),
            new AccionCatalogo(
                accion: 'entity.config_updated',
                prioridad: PrioridadAuditoria::P1,
                politicaMotivo: PoliticaMotivo::Requerido,
                tipoEntidadDefinido: false,
            ),
            new AccionCatalogo(
                accion: 'participacion.updated',
                prioridad: PrioridadAuditoria::P1,
                politicaMotivo: PoliticaMotivo::Requerido,
                tipoEntidadDefinido: false,
            ),
            new AccionCatalogo(
                accion: 'clave_operativa.updated',
                prioridad: PrioridadAuditoria::P1,
                politicaMotivo: PoliticaMotivo::Requerido,
                tipoEntidad: 'clave_operativa',
            ),
            new AccionCatalogo(
                accion: 'clave_operativa.reset',
                prioridad: PrioridadAuditoria::P0,
                politicaMotivo: PoliticaMotivo::Requerido,
                tipoEntidad: 'clave_operativa',
            ),
            new AccionCatalogo(
                accion: 'clave_operativa.deactivated',
                prioridad: PrioridadAuditoria::P0,
                politicaMotivo: PoliticaMotivo::Requerido,
                tipoEntidad: 'clave_operativa',
            ),
            new AccionCatalogo(
                accion: 'clave_operativa.validated',
                prioridad: PrioridadAuditoria::P0,
                politicaMotivo: PoliticaMotivo::Automatico,
                tipoEntidad: 'clave_operativa',
                motivoAutomatico: CodigoMotivo::ErrorOperativo,
            ),
            new AccionCatalogo(
                accion: 'clave_operativa.validation_failed',
                prioridad: PrioridadAuditoria::P0,
                politicaMotivo: PoliticaMotivo::Automatico,
                tipoEntidad: 'clave_operativa',
                motivoAutomatico: CodigoMotivo::IncidenteSeguridad,
            ),
            new AccionCatalogo(
                accion: 'clave_operativa.blocked',
                prioridad: PrioridadAuditoria::P0,
                politicaMotivo: PoliticaMotivo::Automatico,
                tipoEntidad: 'clave_operativa',
                motivoAutomatico: CodigoMotivo::IncidenteSeguridad,
            ),
            new AccionCatalogo(
                accion: 'audit.exported',
                prioridad: PrioridadAuditoria::P1,
                politicaMotivo: PoliticaMotivo::Automatico,
                tipoEntidad: 'audit',
                motivoAutomatico: CodigoMotivo::NoEspecificado,
            ),
            new AccionCatalogo(
                accion: 'audit.retention_purged',
                prioridad: PrioridadAuditoria::P1,
                politicaMotivo: PoliticaMotivo::Automatico,
                tipoEntidad: 'audit',
                motivoAutomatico: CodigoMotivo::NoEspecificado,
            ),
            new AccionCatalogo(
                accion: 'audit.chain_verified',
                prioridad: PrioridadAuditoria::P1,
                politicaMotivo: PoliticaMotivo::Automatico,
                tipoEntidad: 'audit',
                motivoAutomatico: CodigoMotivo::NoEspecificado,
            ),
            new AccionCatalogo(
                accion: 'permission.catalog_synced',
                prioridad: PrioridadAuditoria::P1,
                politicaMotivo: PoliticaMotivo::Automatico,
                tipoEntidad: 'permission_catalog',
                motivoAutomatico: CodigoMotivo::NoEspecificado,
            ),
        ];
    }
}
