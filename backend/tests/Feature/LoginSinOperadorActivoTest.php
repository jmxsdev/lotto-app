<?php

namespace Tests\Feature;

use App\Models\AuditEvent;
use App\Models\Operador;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\EscenariosDeAlcanceGlobal;
use Tests\TestCase;

/**
 * Login de un usuario de negocio sin operador activo.
 *
 * El operador activo es la única fuente del vínculo usuario → entidad del
 * árbol: sin él no hay ámbito que operar y el login no emite credencial. El
 * rechazo es el mismo para «no existe fila en `operadores`» y para «la fila
 * existe pero está inactiva», y llega después de los cortes ya vigentes
 * (credenciales, usuario inactivo, rol, dispositivo, cadena y rol según
 * cliente), de modo que ninguno de esos mensajes cambia.
 *
 * El principal de sistema es el único usuario legítimo sin operador: su
 * alcance es global y no opera una entidad del árbol.
 */
final class LoginSinOperadorActivoTest extends TestCase
{
    use EscenariosDeAlcanceGlobal;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
    }

    private function login(string $email, string $password = 'password', array $headers = [])
    {
        return $this->withHeaders($headers)->postJson('/api/v1/login', [
            'email' => $email,
            'password' => $password,
        ]);
    }

    /**
     * Credenciales emitidas al usuario: un login rechazado no debe sumar ninguna.
     */
    private function tokensDe(User $user): int
    {
        return DB::table('personal_access_tokens')
            ->where('tokenable_type', User::class)
            ->where('tokenable_id', $user->id)
            ->count();
    }

    private function ultimoLoginFallido(): AuditEvent
    {
        return AuditEvent::query()->where('action', 'auth.login_failed')->latest('id')->firstOrFail();
    }

    private function usuarioConRol(string $rol, string $email): User
    {
        return User::factory()->withRole($rol)->create([
            'email' => $email,
            'password' => bcrypt('password'),
        ]);
    }

    /**
     * Contrato del rechazo por operador inactivo: 403, cuerpo de una sola
     * clave, cero credenciales nuevas, `auth.login_failed` con razón estable
     * y ningún `auth.login_succeeded`.
     */
    private function assertRechazoSinOperadorActivo(User $user, array $headers = []): void
    {
        $tokensAntes = $this->tokensDe($user);

        $response = $this->login($user->email, 'password', $headers);

        $response->assertStatus(403)
            ->assertExactJson(['message' => 'Usuario sin operador activo.']);

        $this->assertSame(
            $tokensAntes,
            $this->tokensDe($user),
            'El rechazo no debe emitir credenciales.',
        );

        $this->assertSame(
            'no_active_operator',
            $this->ultimoLoginFallido()->context['failure_reason'],
        );

        $this->assertSame(
            0,
            AuditEvent::query()->where('action', 'auth.login_succeeded')->count(),
            'Un login rechazado no debe registrar auth.login_succeeded.',
        );
    }

    public function test_rol_de_panel_sin_fila_de_operador_es_rechazado_sin_token(): void
    {
        $user = $this->usuarioConRol('master', 'master-sin-operador@test.com');

        $this->assertDatabaseMissing('operadores', ['user_id' => $user->id]);

        $this->assertRechazoSinOperadorActivo($user, ['X-Panel' => 'true']);
    }

    public function test_taquilla_sin_fila_de_operador_es_rechazada_sin_token(): void
    {
        $user = $this->usuarioConRol('taquilla', 'taquilla-sin-operador@test.com');

        $this->assertDatabaseMissing('operadores', ['user_id' => $user->id]);

        // Cliente de escritorio: sin encabezado de panel.
        $this->assertRechazoSinOperadorActivo($user);
    }

    public function test_operador_inactivo_es_rechazado_con_el_mismo_contrato(): void
    {
        $user = $this->usuarioConRol('master', 'master-operador-inactivo@test.com');

        $this->masterEntityFor($user);

        Operador::query()->where('user_id', $user->id)->update(['active' => false]);

        $this->assertDatabaseHas('operadores', [
            'user_id' => $user->id,
            'active' => false,
        ]);

        $this->assertRechazoSinOperadorActivo($user, ['X-Panel' => 'true']);
    }

    public function test_operador_activo_permite_el_login_con_token(): void
    {
        $user = $this->usuarioConRol('master', 'master-con-operador@test.com');

        $this->masterEntityFor($user);

        $response = $this->login($user->email, 'password', ['X-Panel' => 'true']);

        $response->assertOk()
            ->assertJsonPath('role', 'master');

        $this->assertNotEmpty($response->json('token'), 'El login debe emitir un token.');
        $this->assertSame(1, $this->tokensDe($user));
    }

    public function test_el_principal_de_sistema_entra_sin_operador(): void
    {
        $principal = $this->principalDeSistema('principal-sin-operador@lotto.com');

        $this->assertDatabaseMissing('operadores', ['user_id' => $principal->id]);

        $response = $this->login($principal->email, 'password', ['X-Panel' => 'true']);

        $response->assertOk()
            ->assertJsonPath('role', 'system_admin');

        $this->assertNotEmpty($response->json('token'), 'El login de panel debe emitir un token.');
    }

    public function test_taquilla_sin_operador_por_panel_sigue_rechazada_por_rol_de_cliente(): void
    {
        $user = $this->usuarioConRol('taquilla', 'taquilla-panel-sin-operador@test.com');

        $response = $this->login($user->email, 'password', ['X-Panel' => 'true']);

        $response->assertStatus(403)
            ->assertJsonPath('message', 'Las taquillas deben usar la app de escritorio.');

        $this->assertSame('panel_wrong_role', $this->ultimoLoginFallido()->context['failure_reason']);
        $this->assertSame(0, $this->tokensDe($user));
    }

    public function test_rol_de_panel_sin_operador_por_escritorio_sigue_rechazado_por_rol_de_cliente(): void
    {
        $user = $this->usuarioConRol('master', 'master-escritorio-sin-operador@test.com');

        $response = $this->login($user->email);

        $response->assertStatus(403)
            ->assertJsonPath('message', 'Use el panel de administración para acceder.');

        $this->assertSame('taquilla_required', $this->ultimoLoginFallido()->context['failure_reason']);
        $this->assertSame(0, $this->tokensDe($user));
    }

    public function test_usuario_sin_rol_y_sin_operador_sigue_rechazado_por_rol(): void
    {
        $user = User::factory()->create([
            'email' => 'sin-rol-ni-operador@test.com',
            'password' => bcrypt('password'),
        ]);

        $response = $this->login($user->email, 'password', ['X-Panel' => 'true']);

        $response->assertStatus(403)
            ->assertJsonPath('message', 'Usuario sin rol asignado.');

        $this->assertSame('no_role', $this->ultimoLoginFallido()->context['failure_reason']);
        $this->assertSame(0, $this->tokensDe($user));
    }

    public function test_credenciales_invalidas_de_usuario_sin_operador_siguen_devolviendo_401(): void
    {
        $user = $this->usuarioConRol('master', 'master-clave-incorrecta@test.com');

        $response = $this->login($user->email, 'clave-incorrecta', ['X-Panel' => 'true']);

        $response->assertStatus(401)
            ->assertJsonPath('message', 'Credenciales incorrectas');

        $this->assertSame('bad_credentials', $this->ultimoLoginFallido()->context['failure_reason']);
        $this->assertSame(0, $this->tokensDe($user));
    }
}
