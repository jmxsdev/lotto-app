<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Borrado de un super_master denegado por HTTP y ausencia de rutas literales
 * de escritura sobre masters/super_masters.
 *
 * Lo que fija este pin: el DELETE sobre un super_master responde 403 y deja al
 * usuario intacto (registro, rol, operador activo y sin auditoría de borrado),
 * y ninguna ruta registrada expone escritura sobre un segmento literal
 * `masters` o `super_masters`. El escaneo mira la URI, no el tipo de entidad
 * que resuelve un parámetro de ruta.
 */
final class BorradoSuperMasterDenegadoYSinRutasLiteralesDeEscrituraTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    /**
     * Principal de sistema: el único actor que no pertenece a ningún árbol.
     */
    private function administradorGlobal(): User
    {
        $rol = Role::create(['name' => 'system_admin', 'guard_name' => 'api']);
        $rol->givePermissionTo('delete_users');

        return User::factory()->withRole('system_admin')->create();
    }

    public function test_borrar_super_master_por_http_es_rechazado_y_el_usuario_queda_intacto(): void
    {
        $objetivo = User::factory()->withRole('super_master')->create([
            'name' => 'Super Master de Prueba',
            'email' => 'super-master-prueba@lotto.com',
        ]);
        $entidad = $this->superEntityFor($objetivo);

        $this->actingAs($this->administradorGlobal(), 'sanctum')
            ->deleteJson('/api/v1/users/'.$objetivo->id, ['reason_code' => 'employee_offboarding'])
            ->assertStatus(403);

        $this->assertDatabaseHas('users', [
            'id' => $objetivo->id,
            'name' => 'Super Master de Prueba',
            'email' => 'super-master-prueba@lotto.com',
        ]);
        $this->assertDatabaseHas('operadores', [
            'user_id' => $objetivo->id,
            'entidad_tipo' => 'super_master',
            'entidad_id' => $entidad->id,
            'active' => true,
        ]);
        $this->assertTrue($objetivo->fresh()->hasRole('super_master'));
        $this->assertDatabaseMissing('audit_events', [
            'action' => 'user.deleted',
            'entity_id' => $objetivo->id,
        ]);
    }

    public function test_no_existe_ruta_http_de_escritura_con_segmento_literal_masters_ni_super_masters(): void
    {
        $lecturas = [];
        $escrituras = [];

        foreach (Route::getRoutes() as $ruta) {
            $uri = $ruta->uri();

            if (preg_match('#(^|/)(super[-_]?masters?|masters)(/|$)#i', $uri) !== 1) {
                continue;
            }

            foreach ($ruta->methods() as $metodo) {
                if (in_array($metodo, ['GET', 'HEAD'], true)) {
                    $lecturas[] = $metodo.' '.$uri;

                    continue;
                }

                $escrituras[] = $metodo.' '.$uri;
            }
        }

        $this->assertNotSame([], $lecturas, 'El escaneo debe alcanzar al menos el listado de masters.');
        $this->assertSame(
            [],
            $escrituras,
            'No debe existir ninguna ruta HTTP de escritura con segmento literal masters ni super_masters: '.implode(', ', $escrituras),
        );
    }
}
