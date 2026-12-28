<?php

namespace Tests\Unit\Audit;

use App\Audit\AdaptadorPuertoGrabacion;
use Lotto\Kernel\Auditoria\Ports\PuertoGrabacionAuditoria;
use Lotto\KernelLaravel\Auditoria\GrabadorEventosAuditoria;
use Tests\TestCase;

/**
 * Frontera del adaptador de escritura del paquete `kernel-laravel`.
 *
 * La escritura habla el idioma del kernel (puerto + sobre): el puerto se
 * enlaza al grabador del paquete, que delega en el adaptador concreto de la
 * app. La verificación de cadena vive en un único verificador del paquete
 * que usa el hasher del kernel y no importa clases de la app. La consulta
 * es de la app (`AuditQueryService`), porque el alcance por rol/árbol es
 * política de la app.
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
            base_path('packages/kernel-laravel/src/Auditoria/VerificadorCadenaAuditoria.php'),
        );

        $this->assertStringNotContainsString('use App\\', $contenido);
        $this->assertStringContainsString('Lotto\\Kernel\\Auditoria\\Domain\\CalculadorCadenaHash', $contenido);
        $this->assertFileDoesNotExist(
            base_path('packages/kernel-laravel/src/Auditoria/ConsultorEventosAuditoria.php'),
        );
    }

    public function test_el_puerto_de_grabacion_lo_sirve_el_grabador_del_paquete(): void
    {
        $puerto = app(PuertoGrabacionAuditoria::class);

        $this->assertInstanceOf(GrabadorEventosAuditoria::class, $puerto);
        $this->assertNotInstanceOf(AdaptadorPuertoGrabacion::class, $puerto);
    }
}
