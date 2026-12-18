<?php

namespace Tests\Feature;

use App\Models\AuditEvent;
use App\Models\User;
use App\Producto\PerfilLoteria;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Lotto\Kernel\Autorizacion\Domain\CatalogoCapacidades;
use Lotto\Kernel\Autorizacion\Domain\MatrizRolCapacidad;
use Lotto\Kernel\Autorizacion\Domain\PerfilProducto;
use Lotto\Kernel\Jerarquia\Domain\CatalogoNiveles;
use Lotto\KernelLaravel\Auth\SincronizadorPermisosSpatie;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Adaptador Spatie: traduce un `PerfilProducto` del kernel al catálogo de
 * permisos y roles de Spatie (guard `api`), sin tocar los datos ajenos al
 * catálogo y sin emitir auditoría.
 */
final class SincronizadorPermisosSpatieTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Permisos retirados que el seedor entrega al adaptador.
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
     * Permiso de terceros ajeno al catálogo: debe sobrevivir a la sincronización.
     */
    private const PERMISO_TERCERO = 'reporte_externo';

    private const ROL_TERCERO = 'auditor_externo';

    private SincronizadorPermisosSpatie $sincronizador;

    protected function setUp(): void
    {
        parent::setUp();

        $this->sincronizador = new SincronizadorPermisosSpatie;
    }

    public function test_sincroniza_el_catalogo_y_la_matriz_del_perfil_desde_base_vacia(): void
    {
        $perfil = PerfilLoteria::crear();

        $this->sincronizador->sincronizar($perfil, 'api', self::RETIRADOS);

        $catalogo = Permission::query()
            ->where('guard_name', 'api')
            ->pluck('name')
            ->sort()
            ->values()
            ->all();

        $this->assertSame(
            collect(PerfilLoteria::PERMISOS)->sort()->values()->all(),
            $catalogo,
            'El catálogo sincronizado debe ser exactamente el del perfil.',
        );
        $this->assertCount(34, $catalogo, 'El catálogo debe tener 34 permisos.');

        foreach ($perfil->matriz->matriz() as $rol => $capacidades) {
            $rolSpatie = Role::query()
                ->where('name', $rol)
                ->where('guard_name', 'api')
                ->firstOrFail();

            $this->assertSame(
                collect($perfil->matriz->capacidadesDe($rol))->sort()->values()->all(),
                $rolSpatie->permissions()->pluck('name')->sort()->values()->all(),
                "El rol {$rol} debe quedar con las capacidades de la matriz.",
            );
        }

        $superMaster = Role::query()
            ->where('name', 'super_master')
            ->where('guard_name', 'api')
            ->firstOrFail();

        $this->assertSame(
            0,
            $superMaster->permissions()->count(),
            '`super_master` no debe recibir permisos: su acceso es el bypass del gate.',
        );
    }

    public function test_borra_los_permisos_retirados_y_preserva_los_de_terceros(): void
    {
        $this->construirBaseSucia();

        $this->sincronizador->sincronizar(PerfilLoteria::crear(), 'api', self::RETIRADOS);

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
            DB::table('role_has_permissions')
                ->join('permissions', 'permissions.id', '=', 'role_has_permissions.permission_id')
                ->whereIn('permissions.name', self::RETIRADOS)
                ->pluck('permissions.name')
                ->all(),
            'Los permisos retirados no deben quedar asignados a ningún rol.',
        );

        $this->assertTrue(
            Permission::query()
                ->where('name', self::PERMISO_TERCERO)
                ->where('guard_name', 'api')
                ->exists(),
            'Un permiso de terceros ajeno al catálogo debe sobrevivir.',
        );

        $rolTercero = Role::query()
            ->where('name', self::ROL_TERCERO)
            ->where('guard_name', 'api')
            ->firstOrFail();

        $this->assertSame(
            [self::PERMISO_TERCERO],
            $rolTercero->permissions()->pluck('name')->sort()->values()->all(),
            'El rol de terceros debe conservar sus asignaciones.',
        );
    }

    public function test_la_segunda_corrida_es_idempotente_y_no_duplica_permisos(): void
    {
        $this->construirBaseSucia();

        $this->sincronizador->sincronizar(PerfilLoteria::crear(), 'api', self::RETIRADOS);
        $primera = $this->snapshot();

        $this->sincronizador->sincronizar(PerfilLoteria::crear(), 'api', self::RETIRADOS);

        $this->assertSame($primera, $this->snapshot(), 'La segunda corrida debe ser idéntica a la primera.');
        $this->assertSame([], $this->nombresDuplicados(), 'No debe duplicar permisos con el mismo nombre y guard.');
        $this->assertSame([], $this->nombresDuplicados('roles'), 'No debe duplicar roles con el mismo nombre y guard.');
    }

    public function test_el_resumen_coincide_con_el_catalogo_sincronizado(): void
    {
        $resumen = $this->sincronizador->sincronizar(PerfilLoteria::crear(), 'api', self::RETIRADOS);

        $this->assertSame('api', $resumen['guard']);
        $this->assertSame(34, $resumen['permissions']);
        $this->assertSame(
            Permission::query()->where('guard_name', 'api')->count(),
            $resumen['permissions'],
            'El conteo de permisos del resumen debe ser el real.',
        );

        $this->assertSame(
            array_merge(array_keys(PerfilLoteria::MATRIZ), ['super_master']),
            array_keys($resumen['roles']),
            'El resumen debe listar los roles de la matriz y `super_master`, en ese orden.',
        );

        $rolesReales = Role::query()
            ->where('guard_name', 'api')
            ->withCount('permissions')
            ->get();

        foreach ($rolesReales as $rol) {
            $this->assertArrayHasKey($rol->name, $resumen['roles']);
            $this->assertSame(
                $rol->permissions_count,
                $resumen['roles'][$rol->name],
                "El conteo del rol {$rol->name} en el resumen debe ser el real.",
            );
        }

        $this->assertSame(0, $resumen['roles']['super_master']);
    }

    public function test_la_cache_de_spatie_refleja_la_matriz_nueva_sin_flush_manual(): void
    {
        $usuarios = $this->construirBaseViejaYCalentarCache();

        $this->alterarBasePorFueraDeLosModelos();
        $this->assertCacheObsoleta($usuarios);

        // Con los eventos de modelo silenciados Spatie no invalida la caché por
        // su cuenta: el refresco debe venir del propio adaptador.
        Model::withoutEvents(function (): void {
            $this->sincronizador->sincronizar(PerfilLoteria::crear(), 'api', self::RETIRADOS);
        });

        $nombresEnCache = app(PermissionRegistrar::class)
            ->getPermissions()
            ->where('guard_name', 'api')
            ->pluck('name')
            ->sort()
            ->values()
            ->all();

        $this->assertSame(
            collect(PerfilLoteria::PERMISOS)->sort()->values()->all(),
            $nombresEnCache,
            'La caché de Spatie debe reflejar el catálogo nuevo, sin permisos retirados.',
        );

        $banca = User::query()->findOrFail($usuarios['banca']);

        $this->assertTrue($banca->hasPermissionTo('view_bancas'), 'El rol banca debe conservar `view_bancas`.');
        $this->assertFalse($banca->hasPermissionTo('manage_config'), 'El rol banca no debe tener `manage_config`.');
        $this->assertTrue(Gate::forUser($banca)->allows('view_bancas'));
        $this->assertFalse(Gate::forUser($banca)->allows('manage_users'), 'El retirado no debe existir tras sincronizar.');
    }

    public function test_no_asegura_super_master_cuando_el_perfil_no_declara_bypass(): void
    {
        $capacidades = CatalogoCapacidades::desde(PerfilLoteria::PERMISOS);

        $perfil = new PerfilProducto(
            codigo: 'loteria',
            niveles: CatalogoNiveles::seisNiveles(),
            capacidades: $capacidades,
            matriz: MatrizRolCapacidad::desde($capacidades, PerfilLoteria::MATRIZ),
            superMasterBypass: false,
        );

        $resumen = $this->sincronizador->sincronizar($perfil, 'api', []);

        $this->assertFalse(
            Role::query()->where('name', 'super_master')->where('guard_name', 'api')->exists(),
            'Sin bypass declarado no debe crearse el rol `super_master`.',
        );
        $this->assertArrayNotHasKey(
            'super_master',
            $resumen['roles'],
            'El resumen solo debe listar los roles realmente sincronizados.',
        );
        $this->assertSame(array_keys(PerfilLoteria::MATRIZ), array_keys($resumen['roles']));
    }

    public function test_no_emite_eventos_de_auditoria_ni_escribe_en_consola(): void
    {
        ob_start();

        try {
            $this->sincronizador->sincronizar(PerfilLoteria::crear(), 'api', self::RETIRADOS);
            $salida = ob_get_clean();
        } catch (\Throwable $error) {
            ob_end_clean();

            throw $error;
        }

        $this->assertSame('', $salida, 'El adaptador no debe escribir en consola.');
        $this->assertSame(
            0,
            AuditEvent::query()->count(),
            'La auditoría es una unidad propia: el adaptador no debe emitir eventos.',
        );
    }

    public function test_el_adaptador_no_depende_de_clases_de_la_app(): void
    {
        $contenido = file_get_contents(
            base_path('packages/kernel-laravel/src/Auth/SincronizadorPermisosSpatie.php'),
        );

        $this->assertIsString($contenido);
        $this->assertSame(
            0,
            preg_match('/\bApp\\\\/', $contenido),
            'El adaptador recibe el perfil del kernel: no debe referenciar clases de `App\`.',
        );
    }

    public function test_el_adaptador_no_asigna_permisos_directos_a_usuarios(): void
    {
        $infractores = [];

        foreach (glob(base_path('packages/kernel-laravel/src/Auth/*.php')) ?: [] as $archivo) {
            $contenido = file_get_contents($archivo);

            if ($contenido !== false && str_contains($contenido, 'givePermissionTo')) {
                $infractores[] = basename($archivo);
            }
        }

        $this->assertSame(
            [],
            $infractores,
            'Los permisos se asignan solo a roles; asignación directa a usuarios en: '
            .(implode(', ', $infractores) ?: '(ninguno)'),
        );
    }

    /**
     * Base previa con retirados asignados a un rol de la matriz y datos de
     * terceros que la sincronización debe preservar.
     */
    private function construirBaseSucia(): void
    {
        $manageUsers = Permission::create(['name' => 'manage_users', 'guard_name' => 'api']);
        Permission::create(['name' => 'manage_apuestas', 'guard_name' => 'api']);
        $viewComisiones = Permission::create(['name' => 'view_comisiones', 'guard_name' => 'api']);
        Permission::create(['name' => 'manage_comisiones', 'guard_name' => 'api']);

        $viewUsers = Permission::create(['name' => 'view_users', 'guard_name' => 'api']);
        $viewBancas = Permission::create(['name' => 'view_bancas', 'guard_name' => 'api']);

        $banca = Role::create(['name' => 'banca', 'guard_name' => 'api']);
        $banca->givePermissionTo($manageUsers, $viewComisiones, $viewUsers, $viewBancas);

        $reporteExterno = Permission::create(['name' => self::PERMISO_TERCERO, 'guard_name' => 'api']);
        $auditorExterno = Role::create(['name' => self::ROL_TERCERO, 'guard_name' => 'api']);
        $auditorExterno->givePermissionTo($reporteExterno);

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /**
     * Base con una matriz vieja y la caché de Spatie calentada con ella.
     *
     * @return array{banca: int}
     */
    private function construirBaseViejaYCalentarCache(): array
    {
        $manageUsers = Permission::create(['name' => 'manage_users', 'guard_name' => 'api']);
        $viewUsers = Permission::create(['name' => 'view_users', 'guard_name' => 'api']);
        $viewBancas = Permission::create(['name' => 'view_bancas', 'guard_name' => 'api']);

        $banca = Role::create(['name' => 'banca', 'guard_name' => 'api']);
        $banca->givePermissionTo($manageUsers, $viewUsers, $viewBancas);

        Role::create(['name' => 'super_master', 'guard_name' => 'api']);

        $usuarioBanca = User::factory()->create();
        $usuarioBanca->assignRole('banca');

        app(PermissionRegistrar::class)->getPermissions();

        return ['banca' => (int) $usuarioBanca->id];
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
     * @param  array{banca: int}  $usuarios
     */
    private function assertCacheObsoleta(array $usuarios): void
    {
        $banca = User::query()->findOrFail($usuarios['banca']);

        $this->assertTrue(
            Gate::forUser($banca)->allows('manage_users'),
            'La caché debe seguir sirviendo `manage_users` aunque ya no exista en la base.',
        );
        $this->assertFalse(
            Gate::forUser($banca)->allows('manage_config'),
            'La caché debe seguir sin conocer `manage_config` aunque ya exista en la base.',
        );
    }

    /**
     * Estado comparable del catálogo tras una corrida.
     *
     * @return array{
     *     catalogo: array<int, string>,
     *     roles: array<string, array<int, string>>
     * }
     */
    private function snapshot(): array
    {
        $roles = [];

        foreach (Role::query()->where('guard_name', 'api')->orderBy('name')->get() as $rol) {
            $roles[$rol->name] = $rol->permissions()->pluck('name')->sort()->values()->all();
        }

        return [
            'catalogo' => Permission::query()
                ->where('guard_name', 'api')
                ->pluck('name')
                ->sort()
                ->values()
                ->all(),
            'roles' => $roles,
        ];
    }

    /**
     * @return array<int, string>
     */
    private function nombresDuplicados(string $tabla = 'permissions'): array
    {
        return DB::table($tabla)
            ->where('guard_name', 'api')
            ->groupBy('name')
            ->havingRaw('COUNT(*) > 1')
            ->pluck('name')
            ->all();
    }
}
