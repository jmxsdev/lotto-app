<?php

namespace Lotto\KernelLaravel\Auth;

use Lotto\Kernel\Autorizacion\Domain\PerfilProducto;
use Lotto\Kernel\Identidad\Domain\Rol;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Traduce un `PerfilProducto` del kernel puro al catálogo de permisos y roles
 * de Spatie.
 *
 * El perfil recibido es la única fuente de nombres: el adaptador no conoce
 * catálogos propios. Los permisos se crean por código de capacidad, los
 * retirados se borran solo si el llamador los pide, y cada rol de la matriz
 * recibe exactamente sus capacidades. Los permisos y roles ajenos al catálogo
 * se preservan.
 *
 * No emite auditoría ni escribe en consola: devuelve un resumen para que el
 * llamador lo registre si lo necesita.
 */
final class SincronizadorPermisosSpatie
{
    /**
     * Sincroniza el catálogo del perfil sobre el guard indicado.
     *
     * @param  array<int, string>  $permisosRetirados  nombres a borrar del guard
     * @return array{guard: string, permissions: int, roles: array<string, int>}
     */
    public function sincronizar(
        PerfilProducto $perfil,
        string $guardName = 'api',
        array $permisosRetirados = [],
    ): array {
        $registrar = app(PermissionRegistrar::class);
        $registrar->forgetCachedPermissions();

        $codigos = $perfil->capacidades->codigos();

        foreach ($codigos as $codigo) {
            Permission::firstOrCreate(['name' => $codigo, 'guard_name' => $guardName]);
        }

        Permission::query()
            ->whereIn('name', $permisosRetirados)
            ->where('guard_name', $guardName)
            ->delete();

        $roles = [];

        foreach ($perfil->matriz->matriz() as $rol => $capacidades) {
            $capacidadesDelRol = $perfil->matriz->capacidadesDe($rol);

            Role::firstOrCreate(['name' => $rol, 'guard_name' => $guardName])
                ->syncPermissions($capacidadesDelRol);

            $roles[$rol] = count($capacidadesDelRol);
        }

        if ($perfil->superMasterBypass) {
            // `super_master` no entra a la matriz ni recibe permisos: su acceso
            // es el bypass del gate, que vive fuera del catálogo.
            Role::firstOrCreate(['name' => Rol::SuperMaster->value, 'guard_name' => $guardName])
                ->syncPermissions([]);

            $roles[Rol::SuperMaster->value] = 0;
        }

        $registrar->forgetCachedPermissions();

        return [
            'guard' => $guardName,
            'permissions' => count($codigos),
            'roles' => $roles,
        ];
    }
}
