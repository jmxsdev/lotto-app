<?php

namespace Tests\Unit\Audit;

use App\Audit\AdaptadorPuertoGrabacion;
use Lotto\Kernel\Auditoria\Ports\PuertoGrabacionAuditoria;
use Lotto\KernelLaravel\Auditoria\GrabadorEventosAuditoria;
use Tests\TestCase;

/**
 * Frontera del adaptador de escritura del paquete `kernel-laravel`.
 *
 * La escritura habla el idioma del kernel (puerto + sobre) y delega en la
 * implementación que la app enlaza; la verificación de cadena usa el hasher
 * del kernel. La consulta sigue delegando en `AuditQueryService` porque el
 * alcance por rol/árbol es política de la app.
 */
class FronteraAdaptadorEscrituraTest extends TestCase
{
    public function test_la_escritura_del_paquete_no_depende_de_la_app(): void
    {
        $contenido = (string) file_get_contents(
            base_path('packages/kernel-laravel/src/Auditoria/GrabadorEventosAuditoria.php'),
        );

        $this->assertStringNotContainsString('use App\\', $contenido);
        $this->assertStringNotContainsString('App\\Audit', $contenido);
        $this->assertStringNotContainsString('App\\Models', $contenido);
        $this->assertTrue(is_subclass_of(GrabadorEventosAuditoria::class, PuertoGrabacionAuditoria::class));
    }

    public function test_la_verificacion_de_cadena_usa_el_hasher_del_kernel(): void
    {
        $contenido = (string) file_get_contents(
            base_path('packages/kernel-laravel/src/Auditoria/ConsultorEventosAuditoria.php'),
        );

        $this->assertStringNotContainsString('App\\Audit\\AuditChainHasher', $contenido);
        $this->assertStringContainsString('Lotto\\Kernel\\Auditoria\\Domain\\CalculadorCadenaHash', $contenido);
    }

    public function test_el_puerto_de_grabacion_lo_implementa_la_app(): void
    {
        $this->assertInstanceOf(AdaptadorPuertoGrabacion::class, app(PuertoGrabacionAuditoria::class));
    }
}
