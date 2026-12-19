<?php

namespace Tests\Unit\Audit;

use App\Audit\AuditAction;
use App\Audit\AuditEventData;
use InvalidArgumentException;
use Tests\TestCase;
use Throwable;

/**
 * Frontera de la app al construir el sobre de auditoría.
 *
 * El sobre valida el código de motivo con el dominio del kernel; la app
 * traduce ese rechazo a la excepción que sus llamantes ya conocían, para que
 * ningún tipo del kernel cruce la frontera.
 */
class FronteraSobreEventoAuditoriaTest extends TestCase
{
    public function test_un_codigo_de_motivo_desconocido_no_expone_tipos_del_kernel(): void
    {
        try {
            new AuditEventData(
                action: AuditAction::UserDeleted,
                reasonCode: 'texto libre',
            );
        } catch (Throwable $excepcion) {
            $this->assertSame(
                InvalidArgumentException::class,
                $excepcion::class,
                'La app debe rechazar el código con su propia excepción de argumento.',
            );
            $this->assertSame('Unknown audit reason code [texto libre].', $excepcion->getMessage());
            $this->assertNull(
                $excepcion->getPrevious(),
                'La excepción del kernel no debe quedar encadenada en la frontera.',
            );

            return;
        }

        $this->fail('Un código de motivo fuera del conjunto cerrado debe rechazarse.');
    }

    public function test_el_mensaje_del_codigo_desconocido_reporta_el_codigo_sin_espacios(): void
    {
        try {
            new AuditEventData(
                action: AuditAction::UserDeleted,
                reasonCode: '  texto libre  ',
            );
        } catch (Throwable $excepcion) {
            $this->assertSame('Unknown audit reason code [texto libre].', $excepcion->getMessage());

            return;
        }

        $this->fail('Un código de motivo fuera del conjunto cerrado debe rechazarse.');
    }
}
