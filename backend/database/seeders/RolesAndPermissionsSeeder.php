<?php

namespace Database\Seeders;

use App\Audit\AuditAction;
use App\Audit\AuditContext;
use App\Audit\AuditEventData;
use App\Audit\AuditRecorder;
use App\Producto\PerfilLoteria;
use Illuminate\Database\Seeder;
use Lotto\KernelLaravel\Auth\SincronizadorPermisosSpatie;

/**
 * Fuente única del catálogo de permisos por capability (BE-04).
 *
 * - 34 permisos con guard `api`, alineados con la matriz capability × rol de
 *   `docs/dev/permisos-capabilities.md`.
 * - `super_master` no recibe filas: su bypass vive en `Gate::before`.
 * - `syncPermissions` reemplaza la matriz de cada rol (contrato del seeder);
 *   los permisos retirados se borran explícitamente y cualquier permiso de
 *   terceros ajeno al catálogo se tolera (no se destruyen datos).
 *
 * La escritura del catálogo la hace el adaptador `SincronizadorPermisosSpatie`
 * a partir del `PerfilProducto` del kernel; este seeder conserva el catálogo
 * declarado, la lista de retirados y el evento de auditoría.
 */
class RolesAndPermissionsSeeder extends Seeder
{
    /**
     * Catálogo final de permisos (guard `api`).
     *
     * @var array<int, string>
     */
    public const PERMISSIONS = PerfilLoteria::PERMISOS;

    /**
     * Matriz capability × rol (design §"Matriz final").
     *
     * `super_master` se resuelve por bypass y queda fuera de la matriz.
     *
     * @var array<string, array<int, string>>
     */
    public const MATRIX = PerfilLoteria::MATRIZ;

    /**
     * Permisos retirados por BE-04 (se eliminan si existen).
     *
     * @var array<int, string>
     */
    private const RETIRED_PERMISSIONS = [
        'manage_users',
        'manage_apuestas',
        'view_comisiones',
        'manage_comisiones',
    ];

    public function run(): void
    {
        $resumen = app(SincronizadorPermisosSpatie::class)->sincronizar(
            PerfilLoteria::crear(),
            'api',
            self::RETIRED_PERMISSIONS,
        );

        $context = app(AuditContext::class);
        $context->reset();
        $context->forSystem('seeder:RolesAndPermissionsSeeder', null, null, 'seeder');

        try {
            app(AuditRecorder::class)->record(
                AuditAction::PermissionCatalogSynced,
                new AuditEventData(
                    action: AuditAction::PermissionCatalogSynced,
                    entityType: 'permission_catalog',
                    context: [
                        'guard' => $resumen['guard'],
                        'permissions' => $resumen['permissions'],
                        'roles' => $resumen['roles'],
                    ],
                ),
            );
        } finally {
            $context->reset();
        }

        $this->command->info('Roles y permisos creados correctamente.');
    }
}
