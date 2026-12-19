<?php

namespace Tests\Unit\Audit;

use App\Audit\AuditAction;
use App\Audit\AuditRecorder;
use App\Audit\CatalogoAccionesAuditoria;
use App\Audit\CatalogoAccionesPropias;
use App\Exceptions\AuditValidationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Lotto\Kernel\Auditoria\Domain\AccionAuditoria;
use Lotto\Kernel\Auditoria\Domain\CatalogoAcciones;
use Lotto\Kernel\Auditoria\Domain\SobreEventoAuditoria;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use UnhandledMatchError;

/**
 * Acción declarada fuera del catálogo: ningún string arbitrario puede llegar a
 * `audit_events.action`.
 */
final class AccionFueraDelCatalogoDePrueba implements AccionAuditoria
{
    public function __construct(private readonly string $valor) {}

    public function valor(): string
    {
        return $this->valor;
    }

    public function dominio(): string
    {
        return explode('.', $this->valor, 2)[0];
    }
}

/**
 * Clasificación y metadatos del catálogo de auditoría de la app.
 *
 * Las expectativas son literales y se generaron sobre el catálogo vigente
 * antes de centralizarlo en el kernel: el test no consulta el catálogo nuevo
 * para construirlas, así que no es circular.
 */
class CatalogoAccionesAuditoriaTest extends TestCase
{
    use RefreshDatabase;

    private const SIN_TIPO_ENTIDAD = 'sin-tipo-de-entidad-por-defecto';

    public function test_la_union_de_la_base_y_las_propias_es_exactamente_el_catalogo_de_la_app(): void
    {
        $base = CatalogoAcciones::base()->acciones();
        $propias = array_map(
            static fn ($entrada): string => $entrada->accion,
            CatalogoAccionesPropias::entradas(),
        );

        $this->assertCount(58, $base);
        $this->assertCount(18, $propias);
        $this->assertSame([], array_intersect($base, $propias), 'Una acción no puede ser base y propia a la vez.');

        $union = array_merge($base, $propias);
        $valores = AuditAction::values();
        $compuesto = CatalogoAccionesAuditoria::instancia()->acciones();

        sort($union);
        sort($valores);
        sort($compuesto);

        $this->assertCount(76, $union);
        $this->assertSame($valores, $union);
        $this->assertSame($union, $compuesto);
        $this->assertSame($union, array_values(array_unique($union)));
    }

    public function test_la_distribucion_de_prioridad_y_politica_no_cambio(): void
    {
        $prioridades = [];
        $politicas = [];

        foreach (AuditAction::cases() as $accion) {
            $prioridad = $accion->priority()->value;
            $politica = $accion->reasonPolicy()->value;

            $prioridades[$prioridad] = ($prioridades[$prioridad] ?? 0) + 1;
            $politicas[$politica] = ($politicas[$politica] ?? 0) + 1;
        }

        ksort($prioridades);
        ksort($politicas);

        $this->assertSame(['P0' => 43, 'P1' => 32, 'P2' => 1], $prioridades);
        $this->assertSame(['automatic' => 18, 'optional' => 30, 'required' => 28], $politicas);
    }

    #[DataProvider('metadatosPorAccion')]
    public function test_los_metadatos_de_cada_accion_son_los_vigentes(
        string $valor,
        string $prioridad,
        string $politica,
        ?string $tipoEntidad,
        ?string $motivoAutomatico,
    ): void {
        $accion = AuditAction::from($valor);
        $catalogo = CatalogoAccionesAuditoria::instancia();

        $this->assertSame($prioridad, $accion->priority()->value);
        $this->assertSame($politica, $accion->reasonPolicy()->value);
        $this->assertSame($motivoAutomatico, $accion->defaultAutomaticReason());

        $this->assertSame($prioridad, $catalogo->prioridadDe($valor)->value);
        $this->assertSame($politica, $catalogo->politicaDe($valor)->value);
        $this->assertSame($motivoAutomatico, $catalogo->motivoAutomaticoDe($valor)?->value);

        if ($tipoEntidad === self::SIN_TIPO_ENTIDAD) {
            try {
                $accion->entityType();
                $this->fail("La acción [{$valor}] no debe declarar tipo de entidad por defecto.");
            } catch (UnhandledMatchError) {
                // Comportamiento vigente: el llamante debe declarar la entidad.
            }

            return;
        }

        $this->assertSame($tipoEntidad, $accion->entityType());
        $this->assertSame($tipoEntidad, $catalogo->tipoEntidadDe($valor));
    }

    public function test_las_acciones_polimorficas_siguen_sin_tipo_de_entidad_por_defecto(): void
    {
        foreach (['entity.profile_updated', 'entity.config_updated', 'participacion.updated'] as $valor) {
            try {
                AuditAction::from($valor)->entityType();
                $this->fail("La acción [{$valor}] no debe declarar tipo de entidad por defecto.");
            } catch (UnhandledMatchError $excepcion) {
                $this->assertSame('Unhandled match case of type '.AuditAction::class, $excepcion->getMessage());
            }
        }
    }

    public function test_una_accion_fuera_del_catalogo_no_llega_a_la_fila(): void
    {
        $accion = new AccionFueraDelCatalogoDePrueba('user.hacked');

        try {
            app(AuditRecorder::class)->record($accion, new SobreEventoAuditoria(action: $accion));
            $this->fail('Una acción fuera del catálogo debió rechazarse.');
        } catch (AuditValidationException $excepcion) {
            $this->assertSame('action', array_key_first($excepcion->errors()));
        }

        $this->assertDatabaseCount('audit_events', 0);
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string, 3: ?string, 4: ?string}>
     */
    public static function metadatosPorAccion(): array
    {
        return [
            'auth.login_succeeded' => ['auth.login_succeeded', 'P0', 'optional', null, null],
            'auth.login_failed' => ['auth.login_failed', 'P0', 'automatic', null, 'security_incident'],
            'auth.logout' => ['auth.logout', 'P0', 'optional', null, null],
            'auth.token_revoked' => ['auth.token_revoked', 'P1', 'optional', null, null],
            'user.password_reset_by_admin' => ['user.password_reset_by_admin', 'P0', 'required', 'user', null],
            'device.verification_failed' => ['device.verification_failed', 'P1', 'automatic', 'device', 'security_incident'],
            'taquilla.activation_succeeded' => ['taquilla.activation_succeeded', 'P0', 'optional', 'taquilla', null],
            'taquilla.activation_failed' => ['taquilla.activation_failed', 'P0', 'automatic', 'taquilla', 'operational_error'],
            'taquilla.mac_reassigned' => ['taquilla.mac_reassigned', 'P0', 'automatic', 'taquilla', 'security_incident'],
            'clave_cierre.updated' => ['clave_cierre.updated', 'P0', 'optional', 'configuracion', null],
            'user.created' => ['user.created', 'P0', 'optional', 'user', null],
            'user.updated' => ['user.updated', 'P0', 'optional', 'user', null],
            'user.role_changed' => ['user.role_changed', 'P0', 'required', 'user', null],
            'user.permissions_changed' => ['user.permissions_changed', 'P0', 'required', 'user', null],
            'user.activated' => ['user.activated', 'P0', 'optional', 'user', null],
            'user.deactivated' => ['user.deactivated', 'P0', 'required', 'user', null],
            'user.deleted' => ['user.deleted', 'P0', 'required', 'user', null],
            'banca.created' => ['banca.created', 'P1', 'optional', 'banca', null],
            'banca.updated' => ['banca.updated', 'P1', 'optional', 'banca', null],
            'banca.toggled' => ['banca.toggled', 'P0', 'required', 'banca', null],
            'banca.deleted' => ['banca.deleted', 'P0', 'required', 'banca', null],
            'grupo.created' => ['grupo.created', 'P1', 'optional', 'grupo', null],
            'grupo.updated' => ['grupo.updated', 'P1', 'optional', 'grupo', null],
            'grupo.toggled' => ['grupo.toggled', 'P0', 'required', 'grupo', null],
            'grupo.deleted' => ['grupo.deleted', 'P0', 'required', 'grupo', null],
            'grupo.banca_changed' => ['grupo.banca_changed', 'P0', 'required', 'grupo', null],
            'agencia.created' => ['agencia.created', 'P1', 'optional', 'agencia', null],
            'agencia.updated' => ['agencia.updated', 'P1', 'optional', 'agencia', null],
            'agencia.toggled' => ['agencia.toggled', 'P0', 'required', 'agencia', null],
            'agencia.deleted' => ['agencia.deleted', 'P0', 'required', 'agencia', null],
            'agencia.banca_changed' => ['agencia.banca_changed', 'P0', 'required', 'agencia', null],
            'taquilla.created' => ['taquilla.created', 'P1', 'optional', 'taquilla', null],
            'taquilla.updated' => ['taquilla.updated', 'P1', 'optional', 'taquilla', null],
            'taquilla.toggled' => ['taquilla.toggled', 'P0', 'required', 'taquilla', null],
            'taquilla.deleted' => ['taquilla.deleted', 'P0', 'required', 'taquilla', null],
            'taquilla.group_changed' => ['taquilla.group_changed', 'P0', 'required', 'taquilla', null],
            'exchange_rate.created' => ['exchange_rate.created', 'P0', 'optional', 'exchange_rate', null],
            'exchange_rate.updated' => ['exchange_rate.updated', 'P0', 'optional', 'exchange_rate', null],
            'exchange_rate.activated' => ['exchange_rate.activated', 'P0', 'optional', 'exchange_rate', null],
            'commission_defaults.updated' => ['commission_defaults.updated', 'P0', 'optional', 'configuracion', null],
            'cierre.created' => ['cierre.created', 'P1', 'optional', 'cierre_caja', null],
            'cierre.reclosed' => ['cierre.reclosed', 'P0', 'required', 'cierre_caja', null],
            'pago.prize_paid' => ['pago.prize_paid', 'P0', 'optional', 'pago', null],
            'ticket.voided' => ['ticket.voided', 'P0', 'required', 'ticket', null],
            'bet.voided' => ['bet.voided', 'P0', 'required', 'apuesta', null],
            'game.updated' => ['game.updated', 'P1', 'optional', 'juego', null],
            'game.toggled' => ['game.toggled', 'P0', 'optional', 'juego', null],
            'game.prizes_updated' => ['game.prizes_updated', 'P0', 'required', 'juego', null],
            'game.limits_updated' => ['game.limits_updated', 'P0', 'optional', 'juego_limite', null],
            'game.limits_batch_updated' => ['game.limits_batch_updated', 'P1', 'optional', 'juego_limite', null],
            'game.limit_deleted' => ['game.limit_deleted', 'P1', 'required', 'juego_limite', null],
            'config.bet_expiration_window_updated' => ['config.bet_expiration_window_updated', 'P1', 'optional', 'configuracion', null],
            'entity.profile_updated' => ['entity.profile_updated', 'P1', 'optional', self::SIN_TIPO_ENTIDAD, null],
            'entity.config_updated' => ['entity.config_updated', 'P1', 'required', self::SIN_TIPO_ENTIDAD, null],
            'participacion.updated' => ['participacion.updated', 'P1', 'required', self::SIN_TIPO_ENTIDAD, null],
            'clave_operativa.updated' => ['clave_operativa.updated', 'P1', 'required', 'clave_operativa', null],
            'clave_operativa.reset' => ['clave_operativa.reset', 'P0', 'required', 'clave_operativa', null],
            'clave_operativa.deactivated' => ['clave_operativa.deactivated', 'P0', 'required', 'clave_operativa', null],
            'clave_operativa.validated' => ['clave_operativa.validated', 'P1', 'automatic', 'clave_operativa', 'operational_error'],
            'clave_operativa.validation_failed' => ['clave_operativa.validation_failed', 'P1', 'automatic', 'clave_operativa', 'security_incident'],
            'clave_operativa.blocked' => ['clave_operativa.blocked', 'P1', 'automatic', 'clave_operativa', 'security_incident'],
            'draw.scrape_requested' => ['draw.scrape_requested', 'P1', 'optional', 'resultado', null],
            'draw.scrape_all_requested' => ['draw.scrape_all_requested', 'P1', 'optional', 'resultado', null],
            'draw.result_corrected' => ['draw.result_corrected', 'P0', 'required', 'resultado', null],
            'release.published' => ['release.published', 'P1', 'required', 'release', null],
            'audit.exported' => ['audit.exported', 'P1', 'automatic', 'audit', 'unspecified'],
            'audit.retention_purged' => ['audit.retention_purged', 'P1', 'automatic', 'audit', 'unspecified'],
            'audit.chain_verified' => ['audit.chain_verified', 'P1', 'automatic', 'audit', 'unspecified'],
            'permission.catalog_synced' => ['permission.catalog_synced', 'P1', 'automatic', 'permission_catalog', 'unspecified'],
            'exchange_rate.scraped' => ['exchange_rate.scraped', 'P0', 'automatic', 'exchange_rate', 'unspecified'],
            'draw.result_ingested' => ['draw.result_ingested', 'P1', 'automatic', 'resultado', 'unspecified'],
            'draw.settlement_completed' => ['draw.settlement_completed', 'P1', 'automatic', 'resultado', 'unspecified'],
            'ticket.expired' => ['ticket.expired', 'P0', 'automatic', 'ticket', 'unspecified'],
            'bet.expired' => ['bet.expired', 'P0', 'automatic', 'apuesta', 'unspecified'],
            'pago.legacy_reconciled' => ['pago.legacy_reconciled', 'P1', 'automatic', 'pago', 'unspecified'],
            'backfill.completed' => ['backfill.completed', 'P2', 'automatic', 'audit', 'unspecified'],
        ];
    }
}
