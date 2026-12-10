<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class SyncPermissionsCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_sincroniza_permisos_y_roles(): void
    {
        $this->artisan('permissions:sync')->assertExitCode(0);

        $banca = Role::where('name', 'banca')->where('guard_name', 'api')->firstOrFail();
        $super = Role::where('name', 'super_master')->where('guard_name', 'api')->firstOrFail();

        $this->assertCount(28, $banca->permissions);
        $this->assertCount(0, $super->permissions);
        $this->assertDatabaseHas('permissions', ['name' => 'view_bancas', 'guard_name' => 'api']);
        $this->assertDatabaseHas('permissions', ['name' => 'manage_bancas', 'guard_name' => 'api']);
        $this->assertDatabaseMissing('permissions', ['name' => 'manage_users']);
    }

    public function test_es_idempotente(): void
    {
        $this->artisan('permissions:sync')->assertExitCode(0);
        $this->artisan('permissions:sync')->assertExitCode(0);

        $this->assertSame(
            28,
            Role::where('name', 'banca')->where('guard_name', 'api')->firstOrFail()->permissions()->count(),
        );
        $this->assertSame(1, Permission::where('name', 'view_bancas')->count());
    }

    public function test_limpia_permisos_retirados_de_una_base_existente(): void
    {
        // Simula una base con el catálogo viejo (comisiones) asignado a roles.
        $view = Permission::create(['name' => 'view_comisiones', 'guard_name' => 'api']);
        Permission::create(['name' => 'manage_comisiones', 'guard_name' => 'api']);

        $banca = Role::create(['name' => 'banca', 'guard_name' => 'api']);
        $banca->givePermissionTo($view);

        $this->artisan('permissions:sync')->assertExitCode(0);

        $this->assertDatabaseMissing('permissions', ['name' => 'view_comisiones']);
        $this->assertDatabaseMissing('permissions', ['name' => 'manage_comisiones']);
        $this->assertDatabaseMissing('role_has_permissions', ['permission_id' => $view->id]);

        $this->assertSame(
            28,
            Role::where('name', 'banca')->where('guard_name', 'api')->firstOrFail()->permissions()->count(),
        );
    }
}
