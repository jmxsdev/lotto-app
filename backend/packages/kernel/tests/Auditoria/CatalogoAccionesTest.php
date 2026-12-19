<?php

namespace Lotto\Kernel\Tests\Auditoria;

use Lotto\Kernel\Auditoria\Domain\AccionCatalogo;
use Lotto\Kernel\Auditoria\Domain\CatalogoAcciones;
use Lotto\Kernel\Auditoria\Domain\CodigoMotivo;
use Lotto\Kernel\Auditoria\Domain\Excepcion\AccionFueraDelCatalogo;
use Lotto\Kernel\Auditoria\Domain\Excepcion\TipoEntidadNoDefinido;
use Lotto\Kernel\Auditoria\Domain\PoliticaMotivo;
use Lotto\Kernel\Auditoria\Domain\PrioridadAuditoria;
use PHPUnit\Framework\TestCase;

final class CatalogoAccionesTest extends TestCase
{
    private CatalogoAcciones $base;

    protected function setUp(): void
    {
        parent::setUp();

        $this->base = CatalogoAcciones::base();
    }

    public function test_el_catalogo_base_declara_exactamente_las_acciones_compartidas(): void
    {
        $esperadas = [
            'agencia.banca_changed', 'agencia.created', 'agencia.deleted', 'agencia.toggled', 'agencia.updated',
            'audit.chain_verified', 'audit.exported', 'audit.retention_purged',
            'auth.login_failed', 'auth.login_succeeded', 'auth.logout', 'auth.token_revoked',
            'banca.created', 'banca.deleted', 'banca.toggled', 'banca.updated',
            'cierre.created', 'cierre.reclosed',
            'clave_cierre.updated',
            'clave_operativa.blocked', 'clave_operativa.deactivated', 'clave_operativa.reset',
            'clave_operativa.updated', 'clave_operativa.validated', 'clave_operativa.validation_failed',
            'config.bet_expiration_window_updated',
            'device.verification_failed',
            'entity.config_updated', 'entity.profile_updated',
            'game.limit_deleted', 'game.limits_batch_updated', 'game.limits_updated',
            'game.prizes_updated', 'game.toggled', 'game.updated',
            'grupo.banca_changed', 'grupo.created', 'grupo.deleted', 'grupo.toggled', 'grupo.updated',
            'participacion.updated',
            'permission.catalog_synced',
            'taquilla.activation_failed', 'taquilla.activation_succeeded', 'taquilla.created',
            'taquilla.deleted', 'taquilla.group_changed', 'taquilla.mac_reassigned',
            'taquilla.toggled', 'taquilla.updated',
            'user.activated', 'user.created', 'user.deactivated', 'user.deleted',
            'user.password_reset_by_admin', 'user.permissions_changed', 'user.role_changed', 'user.updated',
        ];

        $acciones = $this->base->acciones();

        sort($acciones);

        $this->assertSame($esperadas, $acciones);
        $this->assertSame($acciones, array_values(array_unique($acciones)));
    }

    public function test_la_distribucion_de_prioridad_y_politica_es_la_de_la_base(): void
    {
        $prioridades = [];
        $politicas = [];

        foreach ($this->base->acciones() as $accion) {
            $prioridad = $this->base->prioridadDe($accion)->value;
            $politica = $this->base->politicaDe($accion)->value;

            $prioridades[$prioridad] = ($prioridades[$prioridad] ?? 0) + 1;
            $politicas[$politica] = ($politicas[$politica] ?? 0) + 1;
        }

        ksort($prioridades);
        ksort($politicas);

        $this->assertSame(['P0' => 32, 'P1' => 26], $prioridades);
        $this->assertSame(['automatic' => 11, 'optional' => 23, 'required' => 24], $politicas);
    }

    public function test_los_metadatos_por_accion_son_los_del_catalogo_vigente(): void
    {
        $this->assertSame(PrioridadAuditoria::P0, $this->base->prioridadDe('user.deleted'));
        $this->assertSame(PoliticaMotivo::Requerido, $this->base->politicaDe('user.deleted'));
        $this->assertSame('user', $this->base->tipoEntidadDe('user.deleted'));
        $this->assertNull($this->base->motivoAutomaticoDe('user.deleted'));

        $this->assertSame(PrioridadAuditoria::P1, $this->base->prioridadDe('auth.token_revoked'));
        $this->assertNull($this->base->tipoEntidadDe('auth.login_failed'));
        $this->assertSame(
            CodigoMotivo::IncidenteSeguridad,
            $this->base->motivoAutomaticoDe('auth.login_failed'),
        );

        $this->assertSame('juego_limite', $this->base->tipoEntidadDe('game.limit_deleted'));
        $this->assertSame(PoliticaMotivo::Automatico, $this->base->politicaDe('audit.chain_verified'));
        $this->assertSame(CodigoMotivo::NoEspecificado, $this->base->motivoAutomaticoDe('audit.chain_verified'));
    }

    public function test_una_accion_sin_tipo_de_entidad_por_defecto_no_inventa_uno(): void
    {
        foreach (['entity.profile_updated', 'entity.config_updated', 'participacion.updated'] as $accion) {
            $this->assertTrue($this->base->contiene($accion));

            try {
                $this->base->tipoEntidadDe($accion);
                $this->fail("La acción [{$accion}] no debe declarar tipo de entidad por defecto.");
            } catch (TipoEntidadNoDefinido $excepcion) {
                $this->assertStringContainsString($accion, $excepcion->getMessage());
            }
        }
    }

    public function test_una_accion_fuera_del_catalogo_se_rechaza(): void
    {
        $this->assertFalse($this->base->contiene('user.hacked'));

        $this->expectException(AccionFueraDelCatalogo::class);

        $this->base->obtener('user.hacked');
    }

    public function test_el_catalogo_compuesto_rechaza_acciones_repetidas(): void
    {
        $compuesto = $this->base->con(new AccionCatalogo(
            accion: 'exchange_rate.updated',
            prioridad: PrioridadAuditoria::P0,
            politicaMotivo: PoliticaMotivo::Opcional,
            tipoEntidad: 'exchange_rate',
        ));

        $this->assertTrue($compuesto->contiene('exchange_rate.updated'));
        $this->assertCount(59, $compuesto->acciones());
        $this->assertCount(58, $this->base->acciones());

        $this->expectException(\InvalidArgumentException::class);

        $this->base->con(new AccionCatalogo(
            accion: 'user.deleted',
            prioridad: PrioridadAuditoria::P0,
            politicaMotivo: PoliticaMotivo::Requerido,
            tipoEntidad: 'user',
        ));
    }
}
