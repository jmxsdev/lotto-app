<?php

namespace App\Console\Commands;

use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Console\Command;
use Spatie\Permission\Models\Role;

/**
 * Sincroniza permisos y roles desde PerfilLoteria.
 *
 * Delega en el seeder para que exista una sola fuente de verdad. Es idempotente:
 * se puede ejecutar en cada despliegue sin duplicar filas.
 */
class SyncPermissions extends Command
{
    protected $signature = 'permissions:sync';

    protected $description = 'Sincroniza el catálogo de permisos y la matriz de roles desde PerfilLoteria.';

    public function handle(): int
    {
        $exit = $this->call('db:seed', [
            '--class' => RolesAndPermissionsSeeder::class,
            '--force' => true,
        ]);

        if ($exit !== self::SUCCESS) {
            $this->error('No se pudieron sincronizar los permisos.');

            return $exit;
        }

        $counts = Role::query()
            ->withCount('permissions')
            ->orderBy('name')
            ->get()
            ->map(fn (Role $role): string => "{$role->name}: {$role->permissions_count}")
            ->all();

        $this->newLine();
        $this->info('Permisos sincronizados: '.implode(', ', $counts));

        return self::SUCCESS;
    }
}
