<?php

namespace Tests\Feature;

use App\Models\Banca;
use App\Models\Grupo;
use App\Models\Taquilla;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Lotto\KernelLaravel\Dispositivo\VerifyMac;
use Tests\TestCase;

/**
 * Verificación de dispositivo en las rutas protegidas.
 *
 * Cada rechazo responde 403 con JSON `{"message": ...}` y la cadena de
 * activación (taquilla → local → grupo → banca) se evalúa antes que la
 * comparación de la MAC del header con la MAC registrada.
 */
class VerificacionDispositivoMiddlewareTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    private function usuarioTaquilla(?Taquilla $taquilla): User
    {
        $user = User::factory()->create([
            'taquilla_id' => $taquilla?->id,
        ]);
        $user->assignRole('taquilla');

        return $user;
    }

    private function crearTaquilla(array $atributos = [], bool $grupoActivo = true): Taquilla
    {
        $banca = Banca::factory()->create(['active' => true]);
        $grupo = Grupo::factory()->create([
            'banca_id' => $banca->id,
            'active' => $grupoActivo,
        ]);

        return Taquilla::factory()->create(array_merge([
            'grupo_id' => $grupo->id,
            'active' => true,
            'mac_address' => 'AA:BB:CC:DD:EE:FF',
            'device_fingerprint' => null,
            'last_connection_at' => null,
        ], $atributos));
    }

    public function test_cadena_inactiva_prevalece_sobre_mac_erronea(): void
    {
        $taquilla = $this->crearTaquilla(
            ['device_fingerprint' => 'huella-registrada'],
            grupoActivo: false,
        );
        $user = $this->usuarioTaquilla($taquilla);

        $response = $this->withHeaders([
            'X-Device-MAC' => '11:22:33:44:55:66',
            'X-Device-Fingerprint' => 'huella-registrada',
        ])->actingAs($user, 'sanctum')->getJson('/api/v1/apuestas');

        // La cadena se evalúa primero: el mensaje es el del grupo, no el de MAC.
        $response->assertStatus(403)
            ->assertJsonPath('message', 'La taquilla está pausada porque su grupo está desactivado.');
    }

    public function test_mac_en_minusculas_y_con_espacios_se_normaliza(): void
    {
        $taquilla = $this->crearTaquilla();
        $user = $this->usuarioTaquilla($taquilla);

        $response = $this->withHeaders(['X-Device-MAC' => '  aa:bb:cc:dd:ee:ff  '])
            ->actingAs($user, 'sanctum')->getJson('/api/v1/apuestas');

        $response->assertStatus(200);
    }

    public function test_mac_sin_separadores_se_rechaza_por_formato(): void
    {
        $taquilla = $this->crearTaquilla();
        $user = $this->usuarioTaquilla($taquilla);

        $response = $this->withHeaders(['X-Device-MAC' => 'AABBCCDDEEFF'])
            ->actingAs($user, 'sanctum')->getJson('/api/v1/apuestas');

        $response->assertStatus(403)
            ->assertJsonPath('message', 'Formato de MAC address inválido.');
    }

    public function test_usuario_taquilla_sin_taquilla_asociada_es_rechazado(): void
    {
        $user = $this->usuarioTaquilla(null);

        $response = $this->withHeaders(['X-Device-MAC' => 'AA:BB:CC:DD:EE:FF'])
            ->actingAs($user, 'sanctum')->getJson('/api/v1/apuestas');

        $response->assertStatus(403)
            ->assertJsonPath('message', 'Usuario sin taquilla asociada.');
    }

    public function test_request_exitosa_actualiza_last_connection_at(): void
    {
        $taquilla = $this->crearTaquilla(['device_fingerprint' => 'huella-registrada']);
        $user = $this->usuarioTaquilla($taquilla);

        $this->assertNull($taquilla->fresh()->last_connection_at);

        $response = $this->withHeaders([
            'X-Device-MAC' => 'AA:BB:CC:DD:EE:FF',
            'X-Device-Fingerprint' => 'huella-registrada',
        ])->actingAs($user, 'sanctum')->getJson('/api/v1/apuestas');

        $response->assertStatus(200);

        $this->assertNotNull($taquilla->fresh()->last_connection_at);
    }

    public function test_taquilla_con_huella_registrada_exige_el_header_de_huella(): void
    {
        $taquilla = $this->crearTaquilla(['device_fingerprint' => 'huella-registrada']);
        $user = $this->usuarioTaquilla($taquilla);

        $response = $this->withHeaders(['X-Device-MAC' => 'AA:BB:CC:DD:EE:FF'])
            ->actingAs($user, 'sanctum')->getJson('/api/v1/apuestas');

        $response->assertStatus(403)
            ->assertJsonPath('message', 'Huella digital del dispositivo no coincide.');
    }

    public function test_taquilla_sin_huella_registrada_no_exige_el_header_de_huella(): void
    {
        $taquilla = $this->crearTaquilla(['device_fingerprint' => null]);
        $user = $this->usuarioTaquilla($taquilla);

        $response = $this->withHeaders(['X-Device-MAC' => 'AA:BB:CC:DD:EE:FF'])
            ->actingAs($user, 'sanctum')->getJson('/api/v1/apuestas');

        $response->assertStatus(200);
    }

    public function test_alias_verify_mac_resuelve_el_adaptador_del_paquete(): void
    {
        $this->assertTrue(
            class_exists(VerifyMac::class),
            'El adaptador de verificación de dispositivo debe existir en el paquete de adaptadores.',
        );

        $this->assertSame(
            VerifyMac::class,
            app('router')->getMiddleware()['verify.mac'] ?? null,
            'El alias verify.mac debe apuntar al adaptador del paquete.',
        );

        $this->assertFalse(
            class_exists('App\Http\Middleware\VerifyMac'),
            'La app ya no debe definir su propio middleware de verificación de dispositivo.',
        );
    }
}
