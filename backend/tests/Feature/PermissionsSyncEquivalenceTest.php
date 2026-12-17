<?php

namespace Tests\Feature;

use App\Audit\AuditAction;
use App\Models\AuditEvent;
use App\Models\User;
use App\Producto\PerfilLoteria;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Equivalencia observacional entre las dos vías de sincronización del catálogo
 * de permisos: el seeder y el comando `permissions:sync`.
 *
 * Ambas deben dejar exactamente la matriz declarada en `PerfilLoteria` sobre la
 * misma base previa, sin caché de Spatie obsoleta, sin duplicar filas y sin
 * destruir permisos ni roles ajenos al catálogo.
 */
final class PermissionsSyncEquivalenceTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Permisos retirados del catálogo: no deben existir ni estar asignados.
     *
     * @var array<int, string>
     */
    private const RETIRADOS = [
        'manage_users',
        'manage_apuestas',
        'view_comisiones',
        'manage_comisiones',
    ];

    /**
     * Permiso de terceros ajeno al catálogo, usado para comprobar que las
     * sincronizaciones no destruyen datos que no les pertenecen.
     */
    private const PERMISO_TERCERO = 'reporte_externo';

    private const ROL_TERCERO = 'auditor_externo';

    public function test_seeder_y_comando_producen_la_misma_matriz_desde_base_vacia(): void
    {
        $this->reiniciarBase();

        $this->seed(RolesAndPermissionsSeeder::class);
        $snapshotSeeder = $this->snapshot();

        $this->reiniciarBase();

        $codigoSalida = Artisan::call('permissions:sync');
        $snapshotComando = $this->snapshot();

        $this->assertSame(0, $codigoSalida, '`permissions:sync` debe salir con código 0.');
        $this->assertSame(
            $this->snapshotEsperado(),
            $snapshotSeeder,
            'El seeder debe dejar exactamente la matriz declarada en PerfilLoteria.',
        );
        $this->assertSame(
            $snapshotSeeder,
            $snapshotComando,
            'El comando y el seeder deben dejar la misma matriz desde base vacía.',
        );
    }

    public function test_seeder_y_comando_producen_la_misma_matriz_desde_base_sucia(): void
    {
        $this->reiniciarBase();
        $this->construirBaseSucia();

        $this->seed(RolesAndPermissionsSeeder::class);
        $snapshotSeeder = $this->snapshot();
        $tercerosSeeder = $this->snapshotTerceros();

        $this->reiniciarBase();
        $this->construirBaseSucia();

        $codigoSalida = Artisan::call('permissions:sync');
        $snapshotComando = $this->snapshot();
        $tercerosComando = $this->snapshotTerceros();

        $this->assertSame(0, $codigoSalida, '`permissions:sync` debe salir con código 0 sobre base sucia.');
        $this->assertSame(
            $this->snapshotEsperado(),
            $snapshotSeeder,
            'El seeder debe corregir la base sucia hasta la matriz declarada en PerfilLoteria.',
        );
        $this->assertSame(
            $snapshotSeeder,
            $snapshotComando,
            'El comando y el seeder deben dejar la misma matriz desde base sucia.',
        );
        $this->assertSame(
            $this->tercerosEsperados(),
            $tercerosSeeder,
            'El seeder no debe destruir permisos ni roles ajenos al catálogo.',
        );
        $this->assertSame(
            $tercerosSeeder,
            $tercerosComando,
            'El comando debe preservar los datos de terceros igual que el seeder.',
        );
    }

    public function test_la_matriz_sincronizada_respeta_los_conteos_del_contrato(): void
    {
        $this->reiniciarBase();

        Artisan::call('permissions:sync');
        $snapshot = $this->snapshot();

        $this->assertCount(34, $snapshot['catalogo'], 'El catálogo sincronizado debe tener 34 permisos.');
        $this->assertCount(34, $snapshot['roles']['master'], 'El rol master debe tener 34 permisos.');
        $this->assertCount(28, $snapshot['roles']['banca'], 'El rol banca debe tener 28 permisos.');
        $this->assertCount(24, $snapshot['roles']['grupo'], 'El rol grupo debe tener 24 permisos.');
        $this->assertCount(21, $snapshot['roles']['agencia'], 'El rol agencia debe tener 21 permisos.');
        $this->assertCount(14, $snapshot['roles']['taquilla'], 'El rol taquilla debe tener 14 permisos.');
        $this->assertSame([], $snapshot['roles']['super_master'], '`super_master` no debe tener permisos asignados.');
    }

    public function test_la_cache_de_spatie_refleja_la_matriz_nueva_tras_el_seeder(): void
    {
        $usuarios = $this->construirBaseViejaYCalentarCache();

        $this->alterarBasePorFueraDeLosModelos();
        $this->assertCacheObsoleta($usuarios);

        $this->seed(RolesAndPermissionsSeeder::class);

        $this->assertMatrizNuevaEnCache($usuarios);
    }

    public function test_la_cache_de_spatie_refleja_la_matriz_nueva_tras_el_comando(): void
    {
        $usuarios = $this->construirBaseViejaYCalentarCache();

        $this->alterarBasePorFueraDeLosModelos();
        $this->assertCacheObsoleta($usuarios);

        $this->assertSame(0, Artisan::call('permissions:sync'));

        $this->assertMatrizNuevaEnCache($usuarios);
    }

    public function test_la_cache_de_spatie_se_refresca_con_eventos_de_modelo_silenciados(): void
    {
        $usuarios = $this->construirBaseViejaYCalentarCache();

        $this->alterarBasePorFueraDeLosModelos();
        $this->assertCacheObsoleta($usuarios);

        // `DatabaseSeeder` siembra con los eventos de modelo silenciados: en esa
        // vía Spatie no invalida la caché por su cuenta y el refresco depende
        // del propio seeder.
        Model::withoutEvents(function (): void {
            $this->seed(RolesAndPermissionsSeeder::class);
        });

        $this->assertMatrizNuevaEnCache($usuarios);
    }

    public function test_cada_via_es_idempotente_y_no_duplica_permisos(): void
    {
        $this->reiniciarBase();
        $this->construirBaseSucia();

        $this->seed(RolesAndPermissionsSeeder::class);
        $primeraSeeder = $this->snapshot();
        $this->seed(RolesAndPermissionsSeeder::class);

        $this->assertSame($primeraSeeder, $this->snapshot(), 'La segunda corrida del seeder debe ser idéntica a la primera.');
        $this->assertSame([], $this->nombresDuplicados(), 'El seeder no debe duplicar permisos con el mismo nombre y guard.');

        $this->reiniciarBase();
        $this->construirBaseSucia();

        $this->assertSame(0, Artisan::call('permissions:sync'));
        $primeraComando = $this->snapshot();
        $this->assertSame(0, Artisan::call('permissions:sync'));

        $this->assertSame($primeraComando, $this->snapshot(), 'La segunda corrida del comando debe ser idéntica a la primera.');
        $this->assertSame([], $this->nombresDuplicados(), 'El comando no debe duplicar permisos con el mismo nombre y guard.');
        $this->assertSame($primeraSeeder, $primeraComando, 'Ambas vías deben converger también en la segunda corrida.');
    }

    public function test_los_retirados_no_existen_ni_estan_asignados_tras_cada_via(): void
    {
        $this->reiniciarBase();
        $this->construirBaseSucia();

        $this->seed(RolesAndPermissionsSeeder::class);
        $this->assertRetiradosAusentes();

        $this->reiniciarBase();
        $this->construirBaseSucia();

        $this->assertSame(0, Artisan::call('permissions:sync'));
        $this->assertRetiradosAusentes();
    }

    public function test_cada_corrida_emite_exactamente_un_evento_de_catalogo_sincronizado(): void
    {
        $this->reiniciarBase();
        $this->construirBaseSucia();

        $desdeSeeder = $this->ultimoIdDeAuditoria();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->assertUnicoEventoDeCatalogo($desdeSeeder);

        $this->reiniciarBase();
        $this->construirBaseSucia();

        $desdeComando = $this->ultimoIdDeAuditoria();
        $this->assertSame(0, Artisan::call('permissions:sync'));
        $this->assertUnicoEventoDeCatalogo($desdeComando);
    }

    public function test_el_comando_sale_con_codigo_cero_y_reporta_el_conteo_por_rol(): void
    {
        $this->reiniciarBase();

        $codigoSalida = Artisan::call('permissions:sync');
        $salida = Artisan::output();

        $this->assertSame(0, $codigoSalida, '`permissions:sync` debe salir con código 0.');
        $this->assertStringContainsString('Permisos sincronizados:', $salida);

        foreach (['master: 34', 'banca: 28', 'grupo: 24', 'agencia: 21', 'taquilla: 14', 'super_master: 0'] as $conteo) {
            $this->assertStringContainsString($conteo, $salida, "La salida debe reportar el conteo `{$conteo}`.");
        }
    }

    /**
     * Estado previo sucio: permisos retirados asignados a un rol de la matriz,
     * un permiso del catálogo faltante, una asignación de rol alterada y datos
     * de terceros que deben preservarse.
     */
    private function construirBaseSucia(): void
    {
        $manageUsers = Permission::create(['name' => 'manage_users', 'guard_name' => 'api']);
        Permission::create(['name' => 'manage_apuestas', 'guard_name' => 'api']);
        $viewComisiones = Permission::create(['name' => 'view_comisiones', 'guard_name' => 'api']);
        Permission::create(['name' => 'manage_comisiones', 'guard_name' => 'api']);

        // Catálogo parcial: `manage_config` falta y solo existen algunos permisos.
        $viewUsers = Permission::create(['name' => 'view_users', 'guard_name' => 'api']);
        $viewBancas = Permission::create(['name' => 'view_bancas', 'guard_name' => 'api']);
        $manageLimites = Permission::create(['name' => 'manage_limites', 'guard_name' => 'api']);

        $banca = Role::create(['name' => 'banca', 'guard_name' => 'api']);
        $banca->givePermissionTo($manageUsers, $viewComisiones, $viewUsers, $viewBancas);

        // Asignación alterada: `taquilla` con permisos que no le corresponden.
        $taquilla = Role::create(['name' => 'taquilla', 'guard_name' => 'api']);
        $taquilla->givePermissionTo($manageLimites, $viewBancas);

        $reporteExterno = Permission::create(['name' => self::PERMISO_TERCERO, 'guard_name' => 'api']);
        $auditorExterno = Role::create(['name' => self::ROL_TERCERO, 'guard_name' => 'api']);
        $auditorExterno->givePermissionTo($reporteExterno);

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /**
     * Base con la matriz vieja y la caché de Spatie calentada con ella.
     *
     * @return array{super: int, master: int, banca: int}
     */
    private function construirBaseViejaYCalentarCache(): array
    {
        $manageUsers = Permission::create(['name' => 'manage_users', 'guard_name' => 'api']);
        $viewComisiones = Permission::create(['name' => 'view_comisiones', 'guard_name' => 'api']);
        $viewUsers = Permission::create(['name' => 'view_users', 'guard_name' => 'api']);
        $viewBancas = Permission::create(['name' => 'view_bancas', 'guard_name' => 'api']);

        $banca = Role::create(['name' => 'banca', 'guard_name' => 'api']);
        $banca->givePermissionTo($manageUsers, $viewComisiones, $viewUsers, $viewBancas);

        $master = Role::create(['name' => 'master', 'guard_name' => 'api']);
        $master->givePermissionTo($viewUsers);

        Role::create(['name' => 'super_master', 'guard_name' => 'api']);

        $super = User::factory()->create();
        $super->assignRole('super_master');

        $usuarioMaster = User::factory()->create();
        $usuarioMaster->assignRole('master');

        $usuarioBanca = User::factory()->create();
        $usuarioBanca->assignRole('banca');

        app(PermissionRegistrar::class)->getPermissions();

        return [
            'super' => (int) $super->id,
            'master' => (int) $usuarioMaster->id,
            'banca' => (int) $usuarioBanca->id,
        ];
    }

    /**
     * Altera la base sin pasar por los modelos, de modo que la caché de Spatie
     * quede obsoleta respecto de la base.
     */
    private function alterarBasePorFueraDeLosModelos(): void
    {
        DB::table('permissions')
            ->where('name', 'manage_users')
            ->where('guard_name', 'api')
            ->delete();

        DB::table('permissions')->insert([
            'name' => 'manage_config',
            'guard_name' => 'api',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * Comprueba que la caché calentada sigue sirviendo datos viejos aunque la
     * base ya no los tenga. Sin esta prueba, una sincronización que nunca
     * enfrenta una caché obsoleta pasaría igual.
     *
     * @param  array{super: int, master: int, banca: int}  $usuarios
     */
    private function assertCacheObsoleta(array $usuarios): void
    {
        $this->assertTrue(
            Gate::forUser($this->usuarioFresco($usuarios['super']))->allows('manage_users'),
            'La caché debe seguir sirviendo `manage_users` aunque ya no exista en la base.',
        );
        $this->assertFalse(
            Gate::forUser($this->usuarioFresco($usuarios['master']))->allows('manage_config'),
            'La caché debe seguir sin conocer `manage_config` aunque ya exista en la base.',
        );
    }

    /**
     * @param  array{super: int, master: int, banca: int}  $usuarios
     */
    private function assertMatrizNuevaEnCache(array $usuarios): void
    {
        $nombresEnCache = app(PermissionRegistrar::class)
            ->getPermissions()
            ->where('guard_name', 'api')
            ->pluck('name')
            ->sort()
            ->values()
            ->all();

        $this->assertSame(
            $this->catalogoEsperado(),
            $nombresEnCache,
            'La caché de Spatie debe reflejar el catálogo nuevo, sin permisos retirados.',
        );

        $super = $this->usuarioFresco($usuarios['super']);
        $this->assertFalse(
            Gate::forUser($super)->allows('manage_users'),
            'Tras sincronizar, `manage_users` no debe existir ni en la caché.',
        );
        $this->assertTrue(
            Gate::forUser($super)->allows('manage_config'),
            'Tras sincronizar, `manage_config` debe existir en la caché.',
        );

        $master = $this->usuarioFresco($usuarios['master']);
        $this->assertTrue(
            Gate::forUser($master)->allows('manage_config'),
            'El rol master debe tener `manage_config` tras sincronizar.',
        );
        $this->assertFalse(
            Gate::forUser($master)->allows('manage_users'),
            'El rol master no debe conservar el permiso retirado.',
        );

        $banca = $this->usuarioFresco($usuarios['banca']);
        $this->assertTrue(
            Gate::forUser($banca)->allows('view_bancas'),
            'El rol banca debe conservar `view_bancas` tras sincronizar.',
        );
        $this->assertFalse(
            Gate::forUser($banca)->allows('manage_config'),
            'El rol banca no debe tener `manage_config`.',
        );
    }

    private function usuarioFresco(int $id): User
    {
        return User::query()->findOrFail($id);
    }

    private function reiniciarBase(): void
    {
        DB::table('role_has_permissions')->delete();
        DB::table('model_has_roles')->delete();
        DB::table('model_has_permissions')->delete();
        DB::table('roles')->delete();
        DB::table('permissions')->delete();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /**
     * Estado comparable del catálogo tras una corrida.
     *
     * @return array{
     *     catalogo: array<int, string>,
     *     roles_presentes: array<int, string>,
     *     roles: array<string, array<int, string>>,
     *     retirados: array<int, string>,
     *     retirados_asignados: array<int, string>
     * }
     */
    private function snapshot(): array
    {
        $catalogo = PerfilLoteria::PERMISOS;
        $rolesDeLaMatriz = array_merge(array_keys(PerfilLoteria::MATRIZ), ['super_master']);

        $asignaciones = [];

        foreach ($rolesDeLaMatriz as $rol) {
            $asignaciones[$rol] = $this->permisosAsignados($rol, $catalogo);
        }

        ksort($asignaciones);

        return [
            'catalogo' => Permission::query()
                ->where('guard_name', 'api')
                ->whereIn('name', $catalogo)
                ->pluck('name')
                ->sort()
                ->values()
                ->all(),
            'roles_presentes' => Role::query()
                ->where('guard_name', 'api')
                ->whereIn('name', $rolesDeLaMatriz)
                ->pluck('name')
                ->sort()
                ->values()
                ->all(),
            'roles' => $asignaciones,
            'retirados' => Permission::query()
                ->where('guard_name', 'api')
                ->whereIn('name', self::RETIRADOS)
                ->pluck('name')
                ->sort()
                ->values()
                ->all(),
            'retirados_asignados' => $this->retiradosAsignados(),
        ];
    }

    /**
     * @return array{
     *     catalogo: array<int, string>,
     *     roles_presentes: array<int, string>,
     *     roles: array<string, array<int, string>>,
     *     retirados: array<int, string>,
     *     retirados_asignados: array<int, string>
     * }
     */
    private function snapshotEsperado(): array
    {
        $roles = [];

        foreach (PerfilLoteria::MATRIZ as $rol => $permisos) {
            $roles[$rol] = collect($permisos)->sort()->values()->all();
        }

        $roles['super_master'] = [];
        ksort($roles);

        return [
            'catalogo' => $this->catalogoEsperado(),
            'roles_presentes' => collect(array_merge(array_keys(PerfilLoteria::MATRIZ), ['super_master']))
                ->sort()
                ->values()
                ->all(),
            'roles' => $roles,
            'retirados' => [],
            'retirados_asignados' => [],
        ];
    }

    /**
     * Datos ajenos al catálogo que las sincronizaciones deben preservar.
     *
     * @return array{permisos: array<int, string>, roles: array<int, string>, asignaciones: array<string, array<int, string>>}
     */
    private function snapshotTerceros(): array
    {
        $rolesDeLaMatriz = array_merge(array_keys(PerfilLoteria::MATRIZ), ['super_master']);

        $rolesTerceros = Role::query()
            ->where('guard_name', 'api')
            ->whereNotIn('name', $rolesDeLaMatriz)
            ->pluck('name')
            ->sort()
            ->values()
            ->all();

        $asignaciones = [];

        foreach ($rolesTerceros as $rol) {
            $asignaciones[$rol] = $this->permisosAsignados($rol, null);
        }

        ksort($asignaciones);

        return [
            'permisos' => Permission::query()
                ->where('guard_name', 'api')
                ->whereNotIn('name', array_merge(PerfilLoteria::PERMISOS, self::RETIRADOS))
                ->pluck('name')
                ->sort()
                ->values()
                ->all(),
            'roles' => $rolesTerceros,
            'asignaciones' => $asignaciones,
        ];
    }

    /**
     * @return array{permisos: array<int, string>, roles: array<int, string>, asignaciones: array<string, array<int, string>>}
     */
    private function tercerosEsperados(): array
    {
        return [
            'permisos' => [self::PERMISO_TERCERO],
            'roles' => [self::ROL_TERCERO],
            'asignaciones' => [self::ROL_TERCERO => [self::PERMISO_TERCERO]],
        ];
    }

    /**
     * Permisos asignados a un rol, acotados al catálogo cuando se indica.
     *
     * @param  array<int, string>|null  $catalogo
     * @return array<int, string>
     */
    private function permisosAsignados(string $rol, ?array $catalogo): array
    {
        $rol = Role::query()->where('name', $rol)->where('guard_name', 'api')->first();

        if ($rol === null) {
            return [];
        }

        $consulta = DB::table('role_has_permissions')
            ->join('permissions', 'permissions.id', '=', 'role_has_permissions.permission_id')
            ->where('role_has_permissions.role_id', $rol->id)
            ->where('permissions.guard_name', 'api');

        if ($catalogo !== null) {
            $consulta->whereIn('permissions.name', $catalogo);
        }

        return $consulta->pluck('permissions.name')->sort()->values()->all();
    }

    /**
     * @return array<int, string>
     */
    private function retiradosAsignados(): array
    {
        return DB::table('role_has_permissions')
            ->join('permissions', 'permissions.id', '=', 'role_has_permissions.permission_id')
            ->whereIn('permissions.name', self::RETIRADOS)
            ->pluck('permissions.name')
            ->sort()
            ->values()
            ->all();
    }

    /**
     * @return array<int, string>
     */
    private function catalogoEsperado(): array
    {
        return collect(PerfilLoteria::PERMISOS)->sort()->values()->all();
    }

    /**
     * @return array<int, string>
     */
    private function nombresDuplicados(): array
    {
        return DB::table('permissions')
            ->where('guard_name', 'api')
            ->groupBy('name')
            ->havingRaw('COUNT(*) > 1')
            ->pluck('name')
            ->all();
    }

    private function assertRetiradosAusentes(): void
    {
        $this->assertSame(
            [],
            Permission::query()
                ->where('guard_name', 'api')
                ->whereIn('name', self::RETIRADOS)
                ->pluck('name')
                ->all(),
            'Los permisos retirados no deben existir con guard `api`.',
        );

        $this->assertSame(
            [],
            $this->retiradosAsignados(),
            'Los permisos retirados no deben quedar asignados a ningún rol.',
        );
    }

    private function ultimoIdDeAuditoria(): int
    {
        return (int) (AuditEvent::query()->max('id') ?? 0);
    }

    private function assertUnicoEventoDeCatalogo(int $desdeId): void
    {
        $eventos = AuditEvent::query()
            ->where('action', AuditAction::PermissionCatalogSynced->value)
            ->where('id', '>', $desdeId)
            ->orderBy('id')
            ->get();

        $this->assertCount(1, $eventos, 'Cada corrida debe emitir exactamente un evento de catálogo sincronizado.');

        $evento = $eventos->firstOrFail();

        $this->assertSame('permission_catalog', $evento->entity_type);
        $this->assertSame('api', $evento->context['guard']);
        $this->assertSame(34, $evento->context['permissions']);
        // `context` es una columna JSON: MySQL normaliza el orden de las claves,
        // así que la comparación de conteos no puede exigir orden.
        $this->assertEquals([
            'master' => 34,
            'banca' => 28,
            'grupo' => 24,
            'agencia' => 21,
            'taquilla' => 14,
            'super_master' => 0,
        ], $evento->context['roles']);
    }
}
