<?php

namespace App\Providers;

use App\Audit\AdaptadorPuertoGrabacion;
use App\Audit\AuditContext;
use App\Models\Agencia;
use App\Models\Banca;
use App\Models\CierreCaja;
use App\Models\Grupo;
use App\Models\Master;
use App\Models\SuperMaster;
use App\Models\Taquilla;
use App\Models\Ticket;
use App\Models\User;
use App\Policies\AgenciaPolicy;
use App\Policies\BancaPolicy;
use App\Policies\CierrePolicy;
use App\Policies\GrupoPolicy;
use App\Policies\TaquillaPolicy;
use App\Policies\TicketPolicy;
use App\Policies\UserPolicy;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Foundation\Http\Middleware\TrimStrings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;
use Lotto\Kernel\Auditoria\Ports\PuertoGrabacionAuditoria;
use Lotto\Kernel\Entidades\Domain\ValidadorFicha;
use Lotto\KernelLaravel\Auditoria\GrabadorEventosAuditoria;
use Spatie\Permission\PermissionRegistrar;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Contexto de auditoría por request (incluido Octane). Los jobs y
        // comandos lo reinician explícitamente en su `finally`.
        $this->app->scoped(AuditContext::class, fn () => new AuditContext);

        // El puerto de grabación del kernel lo sirve el grabador del paquete,
        // que delega en el adaptador concreto de la app (construido acá para
        // que el contenedor no se recurse al resolver el puerto).
        $this->app->bind(
            PuertoGrabacionAuditoria::class,
            fn ($app) => new GrabadorEventosAuditoria($app->make(AdaptadorPuertoGrabacion::class)),
        );

        // D-11: reglas de negocio de la ficha inyectadas al validador kernel.
        // El RIF se valida en formato cuando viene; no es obligatorio
        // para crear la entidad.
        $this->app->singleton(ValidadorFicha::class, fn (): ValidadorFicha => new ValidadorFicha(
            '/^[VEJG]-?\d{8}-?\d$/i',
            [],
        ));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Schema::defaultStringLength(191);

        // D-11: la ficha valida caracteres de control por sí misma
        // (`ValidadorFicha`); el trim global de Laravel convierte `\0` en
        // nada antes de que el validador pueda rechazarlo.
        TrimStrings::skipWhen(
            static fn (Request $request): bool => $request->is('api/v1/entidades/*/perfil'),
        );

        Relation::morphMap([
            'super_master' => SuperMaster::class,
            'master' => Master::class,
            'banca' => Banca::class,
            'grupo' => Grupo::class,
            'agencia' => Agencia::class,
            'taquilla' => Taquilla::class,
        ]);

        // Autorización jerárquica de usuarios (issue #84): registro explícito
        // de la policy, además del auto-discovery de Laravel.
        Gate::policy(User::class, UserPolicy::class);

        // Policies de alcance (issue #85). Registro explícito: `CierreCaja`
        // no se resuelve por auto-discovery (`CierrePolicy`).
        Gate::policy(Banca::class, BancaPolicy::class);
        Gate::policy(Grupo::class, GrupoPolicy::class);
        Gate::policy(Agencia::class, AgenciaPolicy::class);
        Gate::policy(Taquilla::class, TaquillaPolicy::class);
        Gate::policy(Ticket::class, TicketPolicy::class);
        Gate::policy(CierreCaja::class, CierrePolicy::class);

        // BE-04: bypass total de `super_master` acotado al catálogo de
        // permisos (guard `api`). El principal de sistema es su espejo: opera
        // cualquier árbol desde el panel existente sin filas de permiso.
        // Devuelve `null` —nunca `false`— cuando la ability no es un permiso,
        // para no interferir con `UserPolicy` ni con el scoping de
        // `AlcanceService` (#85). No usa `getAllPermissions()`: el bypass no
        // depende de asignaciones.
        Gate::before(function (User $user, string $ability): ?bool {
            if (! $user->hasRole('super_master') && ! $user->hasRole('system_admin')) {
                return null;
            }

            $esPermisoDelCatalogo = app(PermissionRegistrar::class)
                ->getPermissions(['name' => $ability, 'guard_name' => 'api'])
                ->isNotEmpty();

            return $esPermisoDelCatalogo ? true : null;
        });

        // Límite dedicado de descarga del instalador (REQ-A3): 10/min por
        // usuario autenticado, o por IP para el serve firmado (sin auth).
        RateLimiter::for('releases-download', fn ($request) => Limit::perMinute(10)
            ->by($request->user()?->id ?: $request->ip()));

        // Feed público del auto-update (TQ-10, D1): 120/min por IP. Generoso:
        // el updater de cada taquilla reanuda descargas parciales (Range).
        RateLimiter::for('releases-feed', fn ($request) => Limit::perMinute(120)
            ->by($request->ip()));
    }
}
