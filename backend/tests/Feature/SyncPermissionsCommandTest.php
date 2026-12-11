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

        $this->assertCount(26, $banca->permissions);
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
            26,
            Role::where('name', 'banca')->where('guard_name', 'api')->firstOrFail()->permissions()->count(),
        );
        $this->assertSame(1, Permission::where('name', 'view_bancas')->count());
    }
}
