<?php

namespace Lotto\Kernel\Tests\Auditoria;

use Lotto\Kernel\Auditoria\Domain\RedactorDatosSensibles;
use PHPUnit\Framework\TestCase;

final class RedactorDatosSensiblesTest extends TestCase
{
    public function test_las_claves_secretas_por_defecto_se_redactan(): void
    {
        $redactor = new RedactorDatosSensibles;

        $resultado = $redactor->redactar([
            'password' => 'super-secreto',
            'password_confirmation' => 'super-secreto',
            'current_password' => 'x',
            'clave_actual' => 'a',
            'clave_nueva' => 'b',
            'clave_cierre' => '9876',
            'token' => 'abc123',
            'access_token' => 't',
            'refresh_token' => 'r',
            'remember_token' => 'm',
            'secret' => 's',
            'api_key' => 'k',
            'authorization' => 'Bearer e',
            'name' => 'Banca Norte',
        ]);

        foreach (array_keys($resultado) as $clave) {
            if ($clave === 'name') {
                $this->assertSame('Banca Norte', $resultado[$clave]);

                continue;
            }

            $this->assertSame(RedactorDatosSensibles::REDACTADO, $resultado[$clave], "La clave [{$clave}] debe redactarse.");
        }
    }

    public function test_las_claves_adicionales_entran_por_construccion(): void
    {
        $redactor = new RedactorDatosSensibles(['PIN_TAQUILLA', 'clave_operativa']);

        $resultado = $redactor->redactar([
            'pin_taquilla' => '1234',
            'CLAVE_OPERATIVA' => 'abcd',
            'name' => 'Banca Norte',
        ]);

        $this->assertSame(RedactorDatosSensibles::REDACTADO, $resultado['pin_taquilla']);
        $this->assertSame(RedactorDatosSensibles::REDACTADO, $resultado['CLAVE_OPERATIVA']);
        $this->assertSame('Banca Norte', $resultado['name']);
    }

    public function test_redacta_en_anidados_preservando_forma_y_orden(): void
    {
        $resultado = (new RedactorDatosSensibles)->redactar([
            'user' => ['email' => 'jdoe@example.com', 'password' => 'x'],
            'items' => [
                ['token' => 't'],
                ['ok' => 'v'],
            ],
        ]);

        $this->assertSame('j***@example.com', $resultado['user']['email']);
        $this->assertSame(RedactorDatosSensibles::REDACTADO, $resultado['user']['password']);
        $this->assertSame(RedactorDatosSensibles::REDACTADO, $resultado['items'][0]['token']);
        $this->assertSame('v', $resultado['items'][1]['ok']);
    }

    public function test_no_toca_claves_no_sensibles(): void
    {
        $carga = [
            'name' => 'Banca Norte',
            'code' => 'B-01',
            'active' => true,
            'amount' => 100.5,
        ];

        $this->assertSame($carga, (new RedactorDatosSensibles)->redactar($carga));
    }

    public function test_enmascara_correos_y_es_idempotente(): void
    {
        $redactor = new RedactorDatosSensibles;

        $this->assertSame('j***@example.com', $redactor->enmascararCorreo('jdoe@example.com'));
        $this->assertSame('a***@b.co', $redactor->enmascararCorreo('a@b.co'));
        $this->assertNull($redactor->enmascararCorreo(null));
        $this->assertNull($redactor->enmascararCorreo('   '));
        $this->assertSame('sin-arroba', $redactor->enmascararCorreo('sin-arroba'));

        $enmascarado = $redactor->enmascararCorreo('jdoe@example.com');

        $this->assertSame($enmascarado, $redactor->enmascararCorreo($enmascarado));
    }

    public function test_enmascara_mac_con_los_dos_separadores(): void
    {
        $redactor = new RedactorDatosSensibles;

        $this->assertSame('AA:BB:CC:**:**:**', $redactor->enmascararMac('AA:BB:CC:DD:EE:FF'));
        $this->assertSame('AA-BB-CC-**-**-**', $redactor->enmascararMac('AA-BB-CC-DD-EE-FF'));
        $this->assertSame('AA:BB:**', $redactor->enmascararMac('AA:BB:CC'));
        $this->assertNull($redactor->enmascararMac(null));
        $this->assertNull($redactor->enmascararMac('   '));
        $this->assertSame('AABBCCDDEEFF', $redactor->enmascararMac('AABBCCDDEEFF'));

        $enmascarada = $redactor->enmascararMac('AA:BB:CC:DD:EE:FF');

        $this->assertSame($enmascarada, $redactor->enmascararMac($enmascarada));
    }

    public function test_hashea_huellas_de_dispositivo_de_forma_determinista(): void
    {
        $redactor = new RedactorDatosSensibles;
        $esperado = hash('sha256', 'device-1');

        $this->assertSame($esperado, $redactor->hashearHuella('device-1'));
        $this->assertSame($esperado, $redactor->hashearHuella($esperado));
        $this->assertSame($esperado, $redactor->hashearHuella(strtoupper($esperado)));
        $this->assertNotSame($esperado, $redactor->hashearHuella('device-2'));
        $this->assertNull($redactor->hashearHuella(null));
        $this->assertNull($redactor->hashearHuella('  '));
    }

    public function test_enmascara_codigos_de_activacion(): void
    {
        $redactor = new RedactorDatosSensibles;

        $this->assertSame('****1234', $redactor->redactar(['activation_code' => 'ABCD1234'])['activation_code']);
        $this->assertSame('****', $redactor->redactar(['activation_code' => 'ABCD'])['activation_code']);
        $this->assertSame('****1234', $redactor->redactar(['activation_code' => '****1234'])['activation_code']);
    }

    public function test_las_claves_especiales_del_payload_se_enmascaran(): void
    {
        $resultado = (new RedactorDatosSensibles)->redactar([
            'email' => 'jdoe@example.com',
            'actor_email' => 'jdoe@example.com',
            'actor_label' => 'jdoe@example.com',
            'actor_label_sin_correo' => 'Banca Norte',
            'mac_address' => 'AA:BB:CC:DD:EE:FF',
            'mac' => 'AA:BB:CC:DD:EE:FF',
            'device_mac' => 'AA:BB:CC:DD:EE:FF',
            'device_fingerprint' => 'device-1',
            'fingerprint' => 'device-1',
            'activation_code' => 'ABCD1234',
        ]);

        $this->assertSame('j***@example.com', $resultado['email']);
        $this->assertSame('j***@example.com', $resultado['actor_email']);
        $this->assertSame('j***@example.com', $resultado['actor_label']);
        $this->assertSame('Banca Norte', $resultado['actor_label_sin_correo']);
        $this->assertSame('AA:BB:CC:**:**:**', $resultado['mac_address']);
        $this->assertSame('AA:BB:CC:**:**:**', $resultado['mac']);
        $this->assertSame('AA:BB:CC:**:**:**', $resultado['device_mac']);
        $this->assertSame(hash('sha256', 'device-1'), $resultado['device_fingerprint']);
        $this->assertSame(hash('sha256', 'device-1'), $resultado['fingerprint']);
        $this->assertSame('****1234', $resultado['activation_code']);
    }

    public function test_redacta_el_texto_del_motivo(): void
    {
        $redactor = new RedactorDatosSensibles;
        $texto = "  token=abc123   Bearer xyz.987\npassword=supersecret ".str_repeat('z', 600).'  ';

        $resultado = $redactor->redactarMotivo($texto);

        $this->assertIsString($resultado);
        $this->assertStringNotContainsString('abc123', $resultado);
        $this->assertStringNotContainsString('xyz.987', $resultado);
        $this->assertStringNotContainsString('supersecret', $resultado);
        $this->assertStringNotContainsString("\n", $resultado);
        $this->assertLessThanOrEqual(500, mb_strlen($resultado));

        $hex = str_repeat('a', 40);

        $this->assertStringNotContainsString($hex, (string) $redactor->redactarMotivo('hash '.$hex));
        $this->assertNull($redactor->redactarMotivo(null));
        $this->assertNull($redactor->redactarMotivo('   '));
    }

    public function test_el_tope_del_texto_del_motivo_entra_por_construccion(): void
    {
        $redactor = new RedactorDatosSensibles([], 10);

        $this->assertSame('1234567890', $redactor->redactarMotivo('12345678901234567890'));
    }

    public function test_aplica_topes_de_profundidad_claves_y_longitud(): void
    {
        $redactor = new RedactorDatosSensibles;

        $profundo = ['n1' => ['n2' => ['n3' => ['n4' => ['n5' => ['n6' => 'fondo']]]]]];
        $esperado = ['n1' => ['n2' => ['n3' => ['n4' => ['n5' => []]]]]];

        $this->assertSame($esperado, $redactor->redactar($profundo));

        $muchasClaves = array_fill(0, 150, 'v');

        $this->assertCount(100, $redactor->redactar($muchasClaves));

        $this->assertSame(2000, mb_strlen($redactor->redactar(['texto' => str_repeat('x', 2500)])['texto']));
    }

    public function test_redactar_es_idempotente(): void
    {
        $redactor = new RedactorDatosSensibles;
        $carga = [
            'email' => 'jdoe@example.com',
            'mac_address' => 'AA:BB:CC:DD:EE:FF',
            'device_fingerprint' => 'device-1',
            'activation_code' => 'ABCD1234',
            'password' => 'secret',
            'reason_text' => 'token=abc',
        ];

        $unaVez = $redactor->redactar($carga);

        $this->assertSame($unaVez, $redactor->redactar($unaVez));
    }

    public function test_redactar_valor_respeta_la_clave(): void
    {
        $redactor = new RedactorDatosSensibles;

        $this->assertSame('Banca', $redactor->redactarValor('Banca', 'name'));
        $this->assertSame(RedactorDatosSensibles::REDACTADO, $redactor->redactarValor('x', 'password'));
        $this->assertSame('j***@example.com', $redactor->redactarValor('jdoe@example.com', 'email'));
    }
}
