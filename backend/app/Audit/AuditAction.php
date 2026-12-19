<?php

namespace App\Audit;

use Lotto\Kernel\Auditoria\Domain\AccionAuditoria;
use Lotto\Kernel\Auditoria\Domain\Excepcion\TipoEntidadNoDefinido;
use UnhandledMatchError;

/**
 * Closed catalogue of auditable actions, expressed as `domain.verb`.
 *
 * Values are versioned API: they must never be renamed or removed. New actions
 * are appended; obsolete actions remain for historical rows.
 *
 * The metadata (priority, reason policy, entity type and automatic reason) is
 * not defined here: it comes from the audit catalogue, which is the single
 * source for the kernel base actions and for this app's own actions.
 */
enum AuditAction: string implements AccionAuditoria
{
    // Authentication, session and access
    case AuthLoginSucceeded = 'auth.login_succeeded';
    case AuthLoginFailed = 'auth.login_failed';
    case AuthLogout = 'auth.logout';
    case AuthTokenRevoked = 'auth.token_revoked';
    case UserPasswordResetByAdmin = 'user.password_reset_by_admin';
    case DeviceVerificationFailed = 'device.verification_failed';
    case TaquillaActivationSucceeded = 'taquilla.activation_succeeded';
    case TaquillaActivationFailed = 'taquilla.activation_failed';
    case TaquillaMacReassigned = 'taquilla.mac_reassigned';
    case ClaveCierreUpdated = 'clave_cierre.updated';

    // Users, roles and permissions
    case UserCreated = 'user.created';
    case UserUpdated = 'user.updated';
    case UserRoleChanged = 'user.role_changed';
    case UserPermissionsChanged = 'user.permissions_changed';
    case UserActivated = 'user.activated';
    case UserDeactivated = 'user.deactivated';
    case UserDeleted = 'user.deleted';

    // Entities and hierarchy
    case BancaCreated = 'banca.created';
    case BancaUpdated = 'banca.updated';
    case BancaToggled = 'banca.toggled';
    case BancaDeleted = 'banca.deleted';
    case GrupoCreated = 'grupo.created';
    case GrupoUpdated = 'grupo.updated';
    case GrupoToggled = 'grupo.toggled';
    case GrupoDeleted = 'grupo.deleted';
    case GrupoBancaChanged = 'grupo.banca_changed';
    case AgenciaCreated = 'agencia.created';
    case AgenciaUpdated = 'agencia.updated';
    case AgenciaToggled = 'agencia.toggled';
    case AgenciaDeleted = 'agencia.deleted';
    case AgenciaBancaChanged = 'agencia.banca_changed';
    case TaquillaCreated = 'taquilla.created';
    case TaquillaUpdated = 'taquilla.updated';
    case TaquillaToggled = 'taquilla.toggled';
    case TaquillaDeleted = 'taquilla.deleted';
    case TaquillaGroupChanged = 'taquilla.group_changed';

    // Money and configuration
    case ExchangeRateCreated = 'exchange_rate.created';
    case ExchangeRateUpdated = 'exchange_rate.updated';
    case ExchangeRateActivated = 'exchange_rate.activated';
    case CommissionDefaultsUpdated = 'commission_defaults.updated';
    case CierreCreated = 'cierre.created';
    case CierreReclosed = 'cierre.reclosed';
    case PagoPrizePaid = 'pago.prize_paid';
    case TicketVoided = 'ticket.voided';
    case BetVoided = 'bet.voided';

    // Games, limits and operational configuration
    case GameUpdated = 'game.updated';
    case GameToggled = 'game.toggled';
    case GamePrizesUpdated = 'game.prizes_updated';
    case GameLimitsUpdated = 'game.limits_updated';
    case GameLimitsBatchUpdated = 'game.limits_batch_updated';
    case GameLimitDeleted = 'game.limit_deleted';
    case ConfigBetExpirationWindowUpdated = 'config.bet_expiration_window_updated';
    case EntityProfileUpdated = 'entity.profile_updated';
    case EntityConfigUpdated = 'entity.config_updated';
    case ParticipacionUpdated = 'participacion.updated';
    case ClaveOperativaUpdated = 'clave_operativa.updated';
    case ClaveOperativaReset = 'clave_operativa.reset';
    case ClaveOperativaDeactivated = 'clave_operativa.deactivated';
    case ClaveOperativaValidated = 'clave_operativa.validated';
    case ClaveOperativaValidationFailed = 'clave_operativa.validation_failed';
    case ClaveOperativaBlocked = 'clave_operativa.blocked';

    // Draws, releases and audit itself
    case DrawScrapeRequested = 'draw.scrape_requested';
    case DrawScrapeAllRequested = 'draw.scrape_all_requested';
    case DrawResultCorrected = 'draw.result_corrected';
    case ReleasePublished = 'release.published';
    case AuditExported = 'audit.exported';
    case AuditRetentionPurged = 'audit.retention_purged';
    case AuditChainVerified = 'audit.chain_verified';
    case PermissionCatalogSynced = 'permission.catalog_synced';

    // System jobs and commands
    case ExchangeRateScraped = 'exchange_rate.scraped';
    case DrawResultIngested = 'draw.result_ingested';
    case DrawSettlementCompleted = 'draw.settlement_completed';
    case TicketExpired = 'ticket.expired';
    case BetExpired = 'bet.expired';
    case PagoLegacyReconciled = 'pago.legacy_reconciled';
    case BackfillCompleted = 'backfill.completed';

    public function valor(): string
    {
        return $this->value;
    }

    public function dominio(): string
    {
        return $this->domain();
    }

    public function domain(): string
    {
        return explode('.', $this->value, 2)[0];
    }

    public function priority(): AuditPriority
    {
        return AuditPriority::from(
            CatalogoAccionesAuditoria::instancia()->prioridadDe($this->value)->value,
        );
    }

    public function reasonPolicy(): ReasonPolicy
    {
        return ReasonPolicy::from(
            CatalogoAccionesAuditoria::instancia()->politicaDe($this->value)->value,
        );
    }

    public function requiresReason(): bool
    {
        return $this->reasonPolicy()->isRequired();
    }

    public function isFailClosed(): bool
    {
        return $this->priority()->isFailClosed();
    }

    /**
     * Polimorphic actions (`entity.*`, `participacion.*`) declare no default
     * entity type: the caller must send it.
     */
    public function entityType(): ?string
    {
        try {
            return CatalogoAccionesAuditoria::instancia()->tipoEntidadDe($this->value);
        } catch (TipoEntidadNoDefinido) {
            throw new UnhandledMatchError('Unhandled match case of type '.self::class);
        }
    }

    /**
     * Code the recorder may persist for events whose reason is automatic.
     */
    public function defaultAutomaticReason(): ?string
    {
        return CatalogoAccionesAuditoria::instancia()->motivoAutomaticoDe($this->value)?->value;
    }

    /**
     * @return array<int, string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $action): string => $action->value, self::cases());
    }
}
