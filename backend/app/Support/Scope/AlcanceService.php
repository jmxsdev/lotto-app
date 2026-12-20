<?php

namespace App\Support\Scope;

use App\Models\Agencia;
use App\Models\Apuesta;
use App\Models\Banca;
use App\Models\CierreCaja;
use App\Models\Grupo;
use App\Models\JuegoLimite;
use App\Models\Master;
use App\Models\Taquilla;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Lotto\Kernel\Identidad\Domain\Nivel;
use Lotto\Kernel\Identidad\Domain\Rol;
use Lotto\Kernel\Jerarquia\Domain\Actor;
use Lotto\Kernel\Jerarquia\Domain\Alcance;
use Lotto\Kernel\Jerarquia\Domain\NodoId;
use Lotto\Kernel\Jerarquia\Domain\NodoJerarquico;
use Lotto\Kernel\Jerarquia\Domain\PoliticaAlcance;
use Lotto\Kernel\Jerarquia\Domain\Recurso;
use Lotto\KernelLaravel\Persistencia\ResolverActor;
use Lotto\KernelLaravel\Persistencia\ResolverNodo;

/**
 * Única implementación del recorrido jerárquico de alcance (issue #85).
 *
 * Capa aditiva: los controllers y las policies delegan aquí. El servicio no
 * reimplementa la jerarquía; delega en los helpers de `User`
 * (`masterBancaIds`, `masterBancaScope`, `masterBancaChainScope`,
 * `masterBancaGroupScope`, `masterCanAccessBanca`).
 *
 * El orden de precedencia depende del contrato de cada endpoint y se fija en
 * las constantes `APUESTAS`, `TICKETS`, `POLICY`, `ENTIDADES`, `CIERRE_ITEM`,
 * `LIMITES` y `JUEGO_VIS` (primer match gana).
 */
final class AlcanceService
{
    public function __construct(
        private ResolverActor $resolverActor,
        private ResolverNodo $resolverNodo,
        private PoliticaAlcance $politica,
    ) {}

    /**
     * Apuesta / Estadística / Reporte (listados de apuestas).
     *
     * @var array<int, string>
     */
    public const APUESTAS = [
        Rol::Taquilla->value,
        Rol::Agencia->value,
        Rol::Grupo->value,
        Rol::Banca->value,
        Rol::Master->value,
        Rol::SuperMaster->value,
    ];

    /**
     * TicketController (listado y ganadores). `agencia` queda fuera del
     * contrato de filas: el controller la admite en `autorizarScope` pero no
     * la filtra, y el servicio preserva esa paridad.
     *
     * @var array<int, string>
     */
    public const TICKETS = [
        Rol::Taquilla->value,
        Rol::Agencia->value,
        Rol::Grupo->value,
        Rol::Banca->value,
        Rol::Master->value,
        Rol::SuperMaster->value,
    ];

    /**
     * `ApuestaPolicy::view/motivoNoAnulable` (ownership por apuesta).
     *
     * @var array<int, string>
     */
    public const POLICY = [
        Rol::SuperMaster->value,
        Rol::Taquilla->value,
        Rol::Agencia->value,
        Rol::Grupo->value,
        Rol::Banca->value,
        Rol::Master->value,
    ];

    /**
     * Listados de entidades, usuarios y cierres.
     *
     * @var array<int, string>
     */
    public const ENTIDADES = [
        Rol::SuperMaster->value,
        Rol::Master->value,
        Rol::Banca->value,
        Rol::Grupo->value,
        Rol::Agencia->value,
        Rol::Taquilla->value,
    ];

    /**
     * Operación sobre una taquilla concreta (cierre de caja): taquilla-first.
     *
     * @var array<int, string>
     */
    public const CIERRE_ITEM = [
        Rol::Taquilla->value,
        Rol::SuperMaster->value,
        Rol::Master->value,
        Rol::Agencia->value,
        Rol::Banca->value,
        Rol::Grupo->value,
    ];

    /**
     * Límites de juego (JuegoController).
     *
     * @var array<int, string>
     */
    public const LIMITES = [
        Rol::SuperMaster->value,
        Rol::Master->value,
        Rol::Banca->value,
        Rol::Agencia->value,
        Rol::Grupo->value,
    ];

    /**
     * Visibilidad de entidades para la matriz de límites (JuegoController).
     *
     * @var array<int, string>
     */
    public const JUEGO_VIS = [
        Rol::Banca->value,
        Rol::Master->value,
        Rol::Grupo->value,
        Rol::Agencia->value,
        Rol::SuperMaster->value,
    ];

    /**
     * Lectura de auditoría (`GET /audit-events`).
     *
     * D-06: cada nivel ve los eventos de su subárbol. `super_master` ve las
     * bancas de su árbol más los eventos globales; `master` las bancas que
     * administra; banca/grupo/agencia/taquilla su propia columna
     * denormalizada. Sin rol se deniega.
     *
     * @var array<int, string>
     */
    public const AUDITORIA = [
        Rol::SuperMaster->value,
        Rol::Master->value,
        Rol::Banca->value,
        Rol::Grupo->value,
        Rol::Agencia->value,
        Rol::Taquilla->value,
    ];

    /** Falta el vínculo con la banca del actor. */
    public const MENSAJE_SIN_BANCA = 'No tienes una banca asociada.';

    /** Falta el vínculo con el grupo del actor. */
    public const MENSAJE_SIN_GRUPO = 'No tienes un grupo asociado.';

    /** Falta el vínculo con la agencia del actor. */
    public const MENSAJE_SIN_AGENCIA = 'No tienes una agencia asociada.';

    /** Falta el vínculo con la taquilla del actor. */
    public const MENSAJE_SIN_TAQUILLA = 'No tienes una taquilla asociada.';

    /**
     * Acotar un listado de apuestas al alcance del actor.
     */
    public function applyToApuestas(Builder $q, User $actor): Builder
    {
        if ($this->esActorDeSistema($actor)) {
            return $q;
        }

        $rol = $this->primerRol($actor, self::APUESTAS);

        if ($rol === null) {
            $this->denegar('No autorizado.');
        }

        return match ($rol) {
            'taquilla' => $q->where('taquilla_id', $this->ambito($actor)->taquillaId()),
            'agencia' => $q->whereHas(
                'taquilla',
                fn (Builder $t) => $t->where('agencia_id', $this->ambito($actor)->agenciaId())
            ),
            'grupo' => $q->whereHas(
                'taquilla.grupo',
                fn (Builder $g) => $g->where('grupo_id', $this->ambito($actor)->grupoId())
            ),
            'banca' => $q->whereHas(
                'taquilla.grupo.banca',
                fn (Builder $b) => $b->where('banca_id', $this->ambito($actor)->bancaId())
            ),
            'master' => $this->aplicarMasterChainScope($q, $actor),
            'super_master' => $this->aplicarSuperScope($q, $actor, 'taquilla.grupo.banca.master', true),
        };
    }

    /**
     * Acotar un listado de tickets al alcance del actor.
     *
     * Sin rol del contrato TICKETS (p. ej. `super_master` o `agencia`) no se
     * agrega filtro: es la paridad con `TicketController`, cuyo fail-closed
     * vive en `autorizarScope`.
     */
    public function applyToTickets(Builder $q, User $actor): Builder
    {
        if ($this->esActorDeSistema($actor)) {
            return $q;
        }

        $rol = $this->primerRol($actor, self::TICKETS);

        return match ($rol) {
            'taquilla' => $q->where('taquilla_id', $this->ambito($actor)->taquillaId()),
            'agencia' => $q->whereHas(
                'taquilla',
                fn (Builder $t) => $t->where('agencia_id', $this->ambito($actor)->agenciaId())
            ),
            'grupo' => $q->whereHas(
                'taquilla.grupo',
                fn (Builder $g) => $g->where('grupo_id', $this->ambito($actor)->grupoId())
            ),
            'banca' => $q->whereHas(
                'taquilla.grupo.banca',
                fn (Builder $b) => $b->where('banca_id', $this->ambito($actor)->bancaId())
            ),
            'master' => $this->aplicarMasterChainScope($q, $actor),
            'super_master' => $this->aplicarSuperScope($q, $actor, 'taquilla.grupo.banca.master', true),
            default => $this->denegar('No autorizado.'),
        };
    }

    /**
     * Acotar el histórico de auditoría al alcance del actor.
     *
     * `super_master` no lleva filtro (global). `master` solo ve eventos con
     * `banca_id` dentro de sus bancas; los eventos globales (`banca_id=null`)
     * quedan reservados a `super_master`. Master sin bancas ve vacío, nunca
     * global. Cualquier otro rol recibe 403 (fail-closed).
     */
    public function applyToAuditoria(Builder $q, User $actor): Builder
    {
        if ($this->esActorDeSistema($actor)) {
            return $q;
        }

        $rol = $this->primerRol($actor, self::AUDITORIA);

        if ($rol === null) {
            $this->denegar('No autorizado.');
        }

        // El histórico global (banca_id nulo) queda reservado a super_master;
        // el resto se acota a las bancas de su árbol (D-02).
        if ($rol === 'super_master') {
            $superId = $this->superId($actor);

            if ($superId === null) {
                return $q->whereRaw('1=0');
            }

            return $q->where(function (Builder $query) use ($superId): void {
                $query->whereNull('banca_id')
                    ->orWhereIn(
                        'banca_id',
                        Banca::query()
                            ->select('id')
                            ->whereHas('master', fn (Builder $m) => $m->where('super_master_id', $superId)),
                    );
            });
        }

        // D-06: cada nivel filtra por su columna denormalizada. El evento de
        // un nivel superior no pertenece al subárbol del nivel inferior.
        if ($rol === 'banca') {
            return $this->ambito($actor)->bancaId()
                ? $q->where('banca_id', (int) $this->ambito($actor)->bancaId())
                : $q->whereRaw('1=0');
        }

        if ($rol === 'grupo') {
            return $this->ambito($actor)->grupoId()
                ? $q->where('grupo_id', (int) $this->ambito($actor)->grupoId())
                : $q->whereRaw('1=0');
        }

        if ($rol === 'agencia') {
            return $this->ambito($actor)->agenciaId()
                ? $q->where('agencia_id', (int) $this->ambito($actor)->agenciaId())
                : $q->whereRaw('1=0');
        }

        if ($rol === 'taquilla') {
            return $this->ambito($actor)->taquillaId()
                ? $q->where('taquilla_id', (int) $this->ambito($actor)->taquillaId())
                : $q->whereRaw('1=0');
        }

        $actorModel = $this->actorPuro($actor);

        if ($actorModel !== null) {
            $ids = collect($actorModel->raices())
                ->filter(fn (NodoId $raiz): bool => $raiz->nivel === Nivel::Master)
                ->flatMap(fn (NodoId $raiz) => Banca::where('master_id', $raiz->id)->pluck('id'));

            return $ids->isEmpty()
                ? $q->whereRaw('1=0')
                : $q->whereNotNull('banca_id')->whereIn('banca_id', $ids);
        }

        return $this->applyToAuditoriaLegacy($q, $actor);
    }

    /**
     * Fallback legacy de auditoría mientras el actor no tenga raíces.
     */
    private function applyToAuditoriaLegacy(Builder $q, User $actor): Builder
    {
        $ids = $actor->masterBancaIds();

        return $ids->isEmpty()
            ? $q->whereRaw('1=0')
            : $q->whereNotNull('banca_id')->whereIn('banca_id', $ids);
    }

    /**
     * Acotar un listado de cierres de caja al alcance del actor.
     *
     * `$mensaje` es el texto de denegación para un rol fuera de catálogo; los
     * mensajes de vínculo faltante los aporta el servicio como constantes.
     */
    public function applyToCierres(Builder $q, User $actor, string $mensaje): Builder
    {
        $rol = $this->primerRol($actor, self::ENTIDADES);

        if ($rol === null) {
            $this->denegar($mensaje);
        }

        if ($rol === 'super_master') {
            return $this->aplicarSuperScope($q, $actor, 'taquilla.grupo.banca.master', true);
        }

        if ($rol === 'master') {
            return $this->aplicarMasterChainScope($q, $actor);
        }

        if ($rol === 'banca') {
            if (! $this->ambito($actor)->bancaId()) {
                $this->denegar(self::MENSAJE_SIN_BANCA);
            }

            return $q->whereHas(
                'taquilla.grupo',
                fn (Builder $g) => $g->where('banca_id', $this->ambito($actor)->bancaId())
            );
        }

        if ($rol === 'grupo') {
            if (! $this->ambito($actor)->grupoId()) {
                $this->denegar(self::MENSAJE_SIN_GRUPO);
            }

            return $q->whereHas(
                'taquilla',
                fn (Builder $t) => $t->where('grupo_id', $this->ambito($actor)->grupoId())
            );
        }

        if ($rol === 'agencia') {
            if (! $this->ambito($actor)->agenciaId()) {
                $this->denegar(self::MENSAJE_SIN_AGENCIA);
            }

            return $q->whereHas(
                'taquilla',
                fn (Builder $t) => $t->where('agencia_id', $this->ambito($actor)->agenciaId())
            );
        }

        // taquilla
        if (! $this->ambito($actor)->taquillaId()) {
            $this->denegar(self::MENSAJE_SIN_TAQUILLA);
        }

        return $q->where('taquilla_id', $this->ambito($actor)->taquillaId());
    }

    /**
     * Acotar un listado de usuarios al alcance del actor.
     *
     * Usa el alcance puro cuando el actor tiene raíces efectivas; si no puede
     * resolverlas, delega en el comportamiento legacy del strangler.
     */
    public function applyToUsuarios(Builder $q, User $actor, string $mensaje): Builder
    {
        $alcance = $this->alcanceDelActor($actor);

        if ($alcance === null || $alcance->esVacio()) {
            return $this->applyToUsuariosLegacy($q, $actor, $mensaje);
        }

        if ($alcance->esGlobal()) {
            return $q;
        }

        return $q->where(function (Builder $query) use ($alcance, $actor): void {
            foreach ($alcance->raices() as $raiz) {
                $query->orWhere(fn (Builder $sub) => $this->aplicarRaizUsuario($sub, $actor, $raiz));
            }
        });
    }

    private function aplicarRaizUsuario(Builder $q, User $actor, NodoId $raiz): Builder
    {
        return match ($raiz->nivel) {
            Nivel::SuperMaster => $this->aplicarUsuariosDeSuper($q, $actor),
            Nivel::Master => $this->aplicarUsuariosDeMaster($q, $actor),
            Nivel::Banca => $this->aplicarUsuariosDeBanca($q, $actor, $raiz->id),
            Nivel::Grupo => $this->aplicarUsuariosDeGrupo($q, $actor, $raiz->id),
            Nivel::Agencia => $this->aplicarUsuariosDeAgencia($q, $actor, $raiz->id),
            Nivel::Taquilla => $q->where('id', $actor->id),
        };
    }

    private function aplicarUsuariosDeMaster(Builder $q, User $actor): Builder
    {
        $ids = $actor->masterBancaIds();

        if ($ids->isEmpty()) {
            return $q->whereRaw('1=0');
        }

        return $this->usuariosConOperadorEn($q, UsuariosPorOperador::entidades('banca', $ids->all()));
    }

    private function aplicarUsuariosDeBanca(Builder $q, User $actor, int $bancaId): Builder
    {
        return $this->usuariosConOperadorEn($q, UsuariosPorOperador::entidades('banca', [$bancaId]));
    }

    private function aplicarUsuariosDeGrupo(Builder $q, User $actor, int $grupoId): Builder
    {
        return $this->usuariosConOperadorEn($q, UsuariosPorOperador::entidades('grupo', [$grupoId]));
    }

    private function aplicarUsuariosDeAgencia(Builder $q, User $actor, int $agenciaId): Builder
    {
        return $this->usuariosConOperadorEn($q, UsuariosPorOperador::entidades('agencia', [$agenciaId]));
    }

    /**
     * Acota un listado de usuarios a los que operan alguna de las entidades
     * indicadas. El vínculo del usuario con el árbol es su operador activo.
     *
     * @param  array<string, array<int, int>>  $porTipo
     */
    private function usuariosConOperadorEn(Builder $q, array $porTipo): Builder
    {
        return UsuariosPorOperador::restringiendo($q, $porTipo);
    }

    /**
     * Usuarios del árbol del super: los que operan una entidad suya, los
     * operadores master y el propio super. Nunca `1=1`: sin operador el
     * alcance es vacío.
     */
    private function aplicarUsuariosDeSuper(Builder $q, User $actor): Builder
    {
        $superId = $this->superId($actor);

        if ($superId === null) {
            return $q->whereRaw('1=0');
        }

        $bancas = Banca::query()
            ->whereHas('master', fn (Builder $m) => $m->where('super_master_id', $superId))
            ->pluck('id')->all();

        $porTipo = UsuariosPorOperador::entidades('banca', $bancas);
        $porTipo['master'] = Master::query()->where('super_master_id', $superId)->pluck('id')->all();

        return $q->where(function (Builder $query) use ($actor, $porTipo): void {
            $query->whereKey($actor->id)
                ->orWhere(fn (Builder $sub) => $this->usuariosConOperadorEn($sub, $porTipo));
        });
    }

    private function alcanceDelActor(User $actor): ?Alcance
    {
        try {
            return Alcance::para($this->resolverActor->para($actor));
        } catch (\RuntimeException) {
            return null;
        }
    }

    /**
     * Alcance del listado de usuarios cuando el actor no se puede representar
     * con raíces efectivas: se resuelve por rol contra el operador del actor.
     */
    public function applyToUsuariosLegacy(Builder $q, User $actor, string $mensaje): Builder
    {
        $rol = $this->primerRol($actor, self::ENTIDADES);

        if ($rol === null) {
            $this->denegar($mensaje);
        }

        if ($rol === 'super_master') {
            return $this->aplicarUsuariosDeSuper($q, $actor);
        }

        if ($rol === 'master') {
            return $this->aplicarUsuariosDeMaster($q, $actor);
        }

        if ($rol === 'banca') {
            $bancaId = $this->ambito($actor)->bancaId();

            if ($bancaId === null) {
                $this->denegar(self::MENSAJE_SIN_BANCA);
            }

            return $this->aplicarUsuariosDeBanca($q, $actor, $bancaId);
        }

        if ($rol === 'grupo') {
            $grupoId = $this->ambito($actor)->grupoId();

            if ($grupoId === null) {
                $this->denegar(self::MENSAJE_SIN_GRUPO);
            }

            return $this->aplicarUsuariosDeGrupo($q, $actor, $grupoId);
        }

        if ($rol === 'agencia') {
            $agenciaId = $this->ambito($actor)->agenciaId();

            if ($agenciaId === null) {
                $this->denegar(self::MENSAJE_SIN_AGENCIA);
            }

            return $this->aplicarUsuariosDeAgencia($q, $actor, $agenciaId);
        }

        // taquilla: solo se ve a sí misma
        return $q->where('id', $actor->id);
    }

    /**
     * ¿El usuario target cuelga del subárbol del actor según la política pura?
     *
     * Devuelve null cuando el target no se puede representar como nodo (cadena
     * incompleta, por ejemplo una taquilla sin agencia) o el actor no se puede
     * resolver. En ese caso el caller usa el fallback legacy del strangler.
     */
    public function usuarioEnSubarbol(User $actor, User $target): ?bool
    {
        $nodo = $this->resolverNodo->paraUsuario($target);

        if ($nodo === null) {
            return null;
        }

        $actorModel = $this->actorPuro($actor);

        if ($actorModel === null) {
            return null;
        }

        return $this->politica->puedeGestionar($actorModel, $nodo)->esPermitido();
    }

    /**
     * Visibilidad de un recurso de negocio según la política pura.
     *
     * Devuelve null cuando el recurso o el actor no se pueden representar como
     * nodo; el caller usa el fallback legacy del strangler.
     */
    private function visibilidadDeEntidad(User $actor, Model $modelo): ?bool
    {
        $nodo = $this->resolverNodo->paraEntidad($modelo);

        if ($nodo === null) {
            return null;
        }

        $actorModel = $this->actorPuro($actor);

        if ($actorModel === null) {
            return null;
        }

        return ! $this->politica->visibilidad($actorModel, new Recurso($nodo))->esVacio();
    }

    private function visibilidadDeRecurso(User $actor, Model $modelo): ?bool
    {
        $nodo = $this->resolverNodo->paraRecurso($modelo);

        if ($nodo === null) {
            return null;
        }

        $actorModel = $this->actorPuro($actor);

        if ($actorModel === null) {
            return null;
        }

        return ! $this->politica->visibilidad($actorModel, new Recurso($nodo))->esVacio();
    }

    /**
     * Decisión de creación/asignación de un rol bajo el padre efectivo.
     *
     * Devuelve null cuando el actor no tiene raíces efectivas (sin operador
     * activo) o su rol no se puede resolver; el caller usa el fallback legacy
     * del strangler.
     */
    public function puedeCrear(User $actor, Rol $rol, NodoJerarquico $padre): ?bool
    {
        $actorModel = $this->actorPuro($actor);

        if ($actorModel === null) {
            return null;
        }

        return $this->politica->puedeCrear($actorModel, $rol, $padre)->esPermitido();
    }

    /**
     * Creación/asignación resolviendo el padre desde los vínculos del alta.
     *
     * Devuelve null cuando el padre no se puede resolver; el caller usa el
     * fallback legacy.
     *
     * @param  array<string, mixed>  $data
     */
    public function puedeCrearPara(User $actor, Rol $rol, array $data, ?User $target = null): ?bool
    {
        $padre = $this->resolverNodo->padreParaRol($rol, $data, $target);

        if ($padre === null) {
            return null;
        }

        return $this->puedeCrear($actor, $rol, $padre);
    }

    /**
     * Decisión de gestión de una entidad según la política pura.
     *
     * Devuelve null cuando la entidad no se puede representar como nodo o el
     * actor no se puede resolver; el caller usa el fallback legacy.
     */
    private function puedeGestionarEntidadPura(User $actor, Model $modelo): ?bool
    {
        $nodo = $this->resolverNodo->paraEntidad($modelo);

        if ($nodo === null) {
            return null;
        }

        $actorModel = $this->actorPuro($actor);

        if ($actorModel === null) {
            return null;
        }

        return $this->politica->puedeGestionar($actorModel, $nodo)->esPermitido();
    }

    /**
     * Id del nodo `SuperMaster` del actor, o null si no es super o no tiene
     * operador activo. Sin raíz no hay árbol: el alcance es vacío.
     */
    private function superId(User $actor): ?int
    {
        $actorModel = $this->actorPuro($actor);

        if ($actorModel === null) {
            return null;
        }

        foreach ($actorModel->raices() as $raiz) {
            if ($raiz->nivel === Nivel::SuperMaster) {
                return (int) $raiz->id;
            }
        }

        return null;
    }

    /**
     * Acota una consulta al árbol del super usando la relación que termina en
     * el nodo `Master` (por ejemplo `banca.master` o
     * `taquilla.grupo.banca.master`).
     */
    private function aplicarSuperScope(
        Builder $q,
        User $actor,
        string $relacion,
        bool $incluirTaquillaEliminada = false,
    ): Builder {
        $superId = $this->superId($actor);

        if ($superId === null) {
            return $q->whereRaw('1=0');
        }

        if ($incluirTaquillaEliminada && str_starts_with($relacion, 'taquilla.')) {
            $resto = substr($relacion, strlen('taquilla.'));

            return $q->whereHas('taquilla', function (Builder $t) use ($superId, $resto): void {
                $t->withTrashed()
                    ->whereHas($resto, fn (Builder $m) => $m->where('super_master_id', $superId));
            });
        }

        return $q->whereHas(
            $relacion,
            fn (Builder $m) => $m->where('super_master_id', $superId),
        );
    }

    /**
     * Actor puro con raíces efectivas, o null si no se puede resolver.
     */
    private function actorPuro(User $actor): ?Actor
    {
        try {
            $actorModel = $this->resolverActor->para($actor);
        } catch (\RuntimeException) {
            return null;
        }

        if (! $actorModel->esSistema() && $actorModel->raices() === []) {
            return null;
        }

        return $actorModel;
    }

    /**
     * Ámbito de negocio del actor: única fuente de sus identificadores de
     * banca, grupo, agencia y taquilla, derivada de su operador activo.
     */
    private function ambito(User $actor): AmbitoDeUsuario
    {
        return AmbitoDeUsuario::desdeOperador($actor);
    }

    /**
     * ¿El actor es el principal de sistema?
     *
     * Es el único actor con alcance global: no tiene rol de negocio, nivel ni
     * raíces. Su identidad se resuelve por el rol Spatie `system_admin` a
     * través del resolver vigente; sin actor resoluble la respuesta es `false`
     * (fail-closed).
     */
    public function esActorDeSistema(User $actor): bool
    {
        return $this->actorPuro($actor)?->esSistema() === true;
    }

    /**
     * Decisión de gestión de un recurso de negocio según la política pura.
     *
     * Devuelve null cuando el recurso no se puede representar como nodo o el
     * actor no se puede resolver.
     */
    private function puedeGestionarRecursoPuro(User $actor, Model $modelo): ?bool
    {
        $nodo = $this->resolverNodo->paraRecurso($modelo);

        if ($nodo === null) {
            return null;
        }

        $actorModel = $this->actorPuro($actor);

        if ($actorModel === null) {
            return null;
        }

        return $this->politica->puedeGestionar($actorModel, $nodo)->esPermitido();
    }

    /**
     * Visibilidad del principal de sistema sobre un recurso: decisión pura
     * sobre el nodo del recurso. Sin nodo resoluble es fail-closed.
     */
    private function visibilidadDeSistema(User $actor, string $entidad, Model $modelo): bool
    {
        return match ($entidad) {
            'super_master', 'master', 'banca', 'grupo', 'agencia', 'taquilla' => $this->visibilidadDeEntidad($actor, $modelo) ?? false,
            'limite', 'apuesta', 'ticket', 'cierre' => $this->visibilidadDeRecurso($actor, $modelo) ?? false,
            default => false,
        };
    }

    /**
     * Gestión del principal de sistema sobre un recurso: decisión pura sobre
     * el nodo del recurso. Sin nodo resoluble es fail-closed.
     *
     * Las ventas y sus cobros no se gestionan desde el alcance global: crear
     * un pago o anular una apuesta o un ticket es escritura financiera y queda
     * fuera de esta unidad. La lectura de esos recursos sigue siendo global
     * (`alcanceDeEntidad`).
     */
    private function gestionDeSistema(User $actor, string $entidad, Model $modelo): bool
    {
        return match ($entidad) {
            'super_master', 'master', 'banca', 'grupo', 'agencia', 'taquilla' => $this->puedeGestionarEntidadPura($actor, $modelo) ?? false,
            'limite', 'cierre' => $this->puedeGestionarRecursoPuro($actor, $modelo) ?? false,
            'apuesta', 'ticket' => false,
            default => false,
        };
    }

    /**
     * Acotar un listado de entidades (`banca|grupo|agencia|taquilla|limite`).
     *
     * `$mensaje` es el texto de denegación para un rol sin listado permitido
     * en ese contexto; los mensajes de vínculo faltante son constantes.
     */
    public function applyToEntidades(Builder $q, User $actor, string $entidad, string $mensaje): Builder
    {
        return match ($entidad) {
            'banca' => $this->applyToBancas($q, $actor, $mensaje),
            'grupo' => $this->applyToGrupos($q, $actor, $mensaje),
            'agencia' => $this->applyToAgencias($q, $actor, $mensaje),
            'taquilla' => $this->applyToTaquillas($q, $actor, $mensaje),
            'limite' => $this->applyToLimites($q, $actor, $mensaje),
            default => $this->denegar($mensaje),
        };
    }

    /** ¿La entidad está dentro del alcance de VISIBILIDAD del actor? */
    public function alcanceDeEntidad(User $actor, string $entidad, Model $modelo): bool
    {
        if ($this->esActorDeSistema($actor)) {
            return $this->visibilidadDeSistema($actor, $entidad, $modelo);
        }

        return match ($entidad) {
            'super_master', 'master' => $this->visibilidadDeEntidad($actor, $modelo) ?? false,
            'banca' => $this->bancaVisible($actor, $modelo),
            'grupo' => $this->grupoVisible($actor, $modelo),
            'agencia' => $this->agenciaVisible($actor, $modelo),
            'taquilla' => $this->taquillaVisible($actor, $modelo),
            'limite' => $this->limiteVisible($actor, $modelo),
            'apuesta' => $this->apuestaVisible($actor, $modelo),
            'ticket' => $this->ticketVisible($actor, $modelo),
            'cierre' => $this->cierreVisible($actor, $modelo),
            default => false,
        };
    }

    /** ¿El actor puede GESTIONAR (crear/editar/borrar) la entidad? */
    public function puedeGestionar(User $actor, string $entidad, Model $modelo): bool
    {
        if ($this->esActorDeSistema($actor)) {
            return $this->gestionDeSistema($actor, $entidad, $modelo);
        }

        return match ($entidad) {
            'super_master', 'master' => $this->puedeGestionarEntidadPura($actor, $modelo) ?? false,
            'banca' => $this->puedeGestionarEntidadPura($actor, $modelo)
                ?? $this->puedeGestionarBanca($actor, $modelo),
            'grupo' => $this->puedeGestionarEntidadPura($actor, $modelo)
                ?? $this->puedeGestionarGrupo($actor, $modelo),
            'agencia' => $this->puedeGestionarEntidadPura($actor, $modelo)
                ?? $this->puedeGestionarAgencia($actor, $modelo),
            'taquilla' => $this->puedeGestionarTaquilla($actor, $modelo),
            'limite' => $this->puedeGestionarLimite($actor, $modelo),
            'apuesta' => $this->apuestaVisible($actor, $modelo),
            'ticket' => $this->ticketVisible($actor, $modelo),
            'cierre' => $this->cierreVisible($actor, $modelo),
            default => false,
        };
    }

    /** ¿El actor puede operar (cerrar caja de) la taquilla indicada? (`CIERRE_ITEM`, agencia→grupo). */
    public function puedeOperarTaquilla(User $actor, Taquilla $taquilla): bool
    {
        $rol = $this->primerRol($actor, self::CIERRE_ITEM);

        // La agencia conserva la variante agencia→grupo para operar taquillas
        // de su mismo grupo, que no se deduce del subárbol de la agencia.
        if ($rol === 'agencia') {
            return $this->puedeOperarTaquillaLegacy($actor, $taquilla);
        }

        $nodo = $this->resolverNodo->paraEntidad($taquilla);

        if ($nodo !== null) {
            $actorModel = $this->actorPuro($actor);

            if ($actorModel !== null) {
                return $this->politica->puedeOperar($actorModel, $nodo)->esPermitido();
            }
        }

        return $this->puedeOperarTaquillaLegacy($actor, $taquilla);
    }

    /**
     * Fallback legacy de operación de taquilla.
     */
    private function puedeOperarTaquillaLegacy(User $actor, Taquilla $taquilla): bool
    {
        $rol = $this->primerRol($actor, self::CIERRE_ITEM);

        if ($rol === 'taquilla') {
            return $this->ambito($actor)->taquillaId() !== null
                && (int) $this->ambito($actor)->taquillaId() === (int) $taquilla->id;
        }

        if ($rol === 'super_master') {
            $superId = $this->superId($actor);

            return $superId !== null
                && (int) $taquilla->grupo?->banca?->master?->super_master_id === $superId;
        }

        $bancaId = $taquilla->grupo?->banca_id;

        if ($rol === 'master') {
            return $bancaId !== null && $actor->masterCanAccessBanca((int) $bancaId);
        }

        if ($rol === 'agencia') {
            if ($this->ambito($actor)->agenciaId() === null) {
                return false;
            }

            if ((int) $this->ambito($actor)->agenciaId() === (int) $taquilla->agencia_id) {
                return true;
            }

            return $taquilla->grupo?->agencias()
                ->where('id', $this->ambito($actor)->agenciaId())
                ->exists() ?? false;
        }

        if ($rol === 'banca') {
            return $this->ambito($actor)->bancaId() !== null
                && $bancaId !== null
                && (int) $this->ambito($actor)->bancaId() === (int) $bancaId;
        }

        if ($rol === 'grupo') {
            return $this->ambito($actor)->grupoId() !== null
                && (int) $this->ambito($actor)->grupoId() === (int) $taquilla->grupo_id;
        }

        return false;
    }

    /**
     * Entidades del tipo consultado visibles para el rol (`JUEGO_VIS`).
     *
     * Contrato literal de la matriz de límites de `JuegoController`:
     * super_master y master ven todas las de su alcance; banca solo las de su
     * propia cadena; grupo su grupo, su banca y sus taquillas; agencia su
     * grupo, su banca y sus taquillas. Rol ausente o fuera de catálogo:
     * colección vacía (fail-closed).
     *
     * El tipo `master` es el primer hijo del super_master y sigue el recorte
     * del listado de masters: sin raíz (el alcance de masters no admite filtro
     * de entidad raíz).
     *
     * @param  array{tipo: string, id: int}|null  $raiz
     * @return Collection<int, Master|Banca|Grupo|Agencia|Taquilla>
     */
    public function entidadesVisibles(User $actor, string $tipo, ?array $raiz = null): Collection
    {
        if ($tipo === 'master') {
            return $this->mastersVisibles($actor);
        }

        $query = match ($tipo) {
            'banca' => Banca::query(),
            'grupo' => Grupo::query(),
            'agencia' => Agencia::query(),
            'taquilla' => Taquilla::query(),
        };

        if ($this->esActorDeSistema($actor)) {
            // Alcance global: sin filtro por rol. La raíz de la pestaña sigue
            // intersectando más abajo.
        } elseif ($actor->hasRole('banca')) {
            if ($tipo === 'banca') {
                $query->whereKey($this->ambito($actor)->bancaId());
            } elseif ($tipo === 'grupo') {
                $query->where('banca_id', $this->ambito($actor)->bancaId());
            } elseif ($tipo === 'agencia') {
                $query->whereHas('grupo', fn ($q) => $q->where('banca_id', $this->ambito($actor)->bancaId()));
            } else {
                $query->whereHas('grupo', fn ($q) => $q->where('banca_id', $this->ambito($actor)->bancaId()));
            }
        } elseif ($actor->hasRole('master')) {
            // master ve solo las bancas que administra y su descendencia;
            // sin bancas asignadas ve NADA (whereRaw 1=0, nunca global)
            $ids = $this->bancasDeMaster($actor);
            if ($ids->isEmpty()) {
                $query->whereRaw('1=0');
            } elseif ($tipo === 'banca') {
                $query->whereIn('id', $ids);
            } elseif ($tipo === 'grupo') {
                $query->whereIn('banca_id', $ids);
            } elseif ($tipo === 'agencia') {
                $query->whereHas('grupo', fn ($q) => $q->whereIn('banca_id', $ids));
            } else {
                $query->whereHas('grupo', fn ($q) => $q->whereIn('banca_id', $ids));
            }
        } elseif ($actor->hasRole('grupo')) {
            if ($tipo === 'grupo') {
                $query->whereKey($this->ambito($actor)->grupoId());
            } elseif ($tipo === 'banca') {
                $query->whereKey($this->ambito($actor)->bancaId());
            } else {
                $query->where('grupo_id', $this->ambito($actor)->grupoId());
            }
        } elseif ($actor->hasRole('agencia')) {
            if ($tipo === 'grupo') {
                $query->whereKey($this->ambito($actor)->grupoId());
            } elseif ($tipo === 'banca') {
                $query->whereKey($this->ambito($actor)->bancaId());
            } elseif ($tipo === 'agencia') {
                if ($this->ambito($actor)->agenciaId() === null) {
                    $query->whereRaw('1=0');
                } else {
                    $query->whereKey($this->ambito($actor)->agenciaId());
                }
            } else {
                $query->where('agencia_id', $this->ambito($actor)->agenciaId());
            }
        } elseif ($actor->hasRole('super_master')) {
            $superId = $this->superId($actor);

            if ($superId === null) {
                $query->whereRaw('1=0');
            } elseif ($tipo === 'banca') {
                $query->whereHas('master', fn ($q) => $q->where('super_master_id', $superId));
            } elseif ($tipo === 'grupo') {
                $query->whereHas('banca.master', fn ($q) => $q->where('super_master_id', $superId));
            } elseif ($tipo === 'agencia') {
                $query->whereHas('grupo.banca.master', fn ($q) => $q->where('super_master_id', $superId));
            } else {
                $query->whereHas('grupo.banca.master', fn ($q) => $q->where('super_master_id', $superId));
            }
        } else {
            // Rol ausente o fuera de catálogo: fail-closed.
            return collect();
        }

        // Intersección con raíz (mini-alcance de las pestañas de entidad):
        // scope=grupos&banca_id=X → grupos de la banca X; scope=taquillas&banca_id=X
        // → taquillas de la banca X; scope=taquillas&grupo_id=Y → taquillas del grupo Y.
        if ($raiz !== null && $raiz['tipo'] === 'banca') {
            if ($tipo === 'grupo') {
                $query->where('banca_id', $raiz['id']);
            } elseif ($tipo === 'agencia') {
                $query->whereHas('grupo', fn ($q) => $q->where('banca_id', $raiz['id']));
            } elseif ($tipo === 'taquilla') {
                $query->whereHas('grupo', fn ($q) => $q->where('banca_id', $raiz['id']));
            }
        } elseif ($raiz !== null && $raiz['tipo'] === 'grupo') {
            if ($tipo === 'agencia') {
                $query->where('grupo_id', $raiz['id']);
            } elseif ($tipo === 'taquilla') {
                $query->where('grupo_id', $raiz['id']);
            }
        }

        return $query->orderBy('id')->get(['id', 'name']);
    }

    /**
     * Masters visibles para el actor en la matriz de límites.
     *
     * Mismo recorte que el listado de masters del panel: el principal de
     * sistema ve los de todos los árboles, el super_master los de su árbol,
     * el master solo su propia entidad y los roles por debajo de master no
     * tienen este alcance (colección vacía, fail-closed).
     *
     * @return Collection<int, Master>
     */
    private function mastersVisibles(User $actor): Collection
    {
        if ($this->esActorDeSistema($actor)) {
            return Master::query()->orderBy('id')->get(['id', 'name']);
        }

        if ($actor->hasRole('banca') || $actor->hasRole('grupo') || $actor->hasRole('agencia')) {
            return collect();
        }

        if ($actor->hasRole('master')) {
            $masterId = $actor->master_entity_id;

            return $masterId === null
                ? collect()
                : Master::query()->whereKey($masterId)->orderBy('id')->get(['id', 'name']);
        }

        if ($actor->hasRole('super_master')) {
            $superId = $this->superId($actor);

            return $superId === null
                ? collect()
                : Master::query()->where('super_master_id', $superId)->orderBy('id')->get(['id', 'name']);
        }

        // Rol ausente o fuera de catálogo: fail-closed.
        return collect();
    }

    /**
     * IDs de las entidades del tipo consultado visibles para el rol, sin
     * intersección de raíz (expansión de alcance de `JuegoController`).
     *
     * Conserva el orden de ramas original (`banca|agencia` antes que `master`,
     * y `grupo|agencia` en el tipo grupo), que no coincide con `JUEGO_VIS`.
     * Rol ausente o fuera de catálogo: denegación 403 (fail-closed).
     *
     * @return Collection<int, int|null>
     */
    public function idsPorTipo(User $actor, string $singular): Collection
    {
        if ($this->esActorDeSistema($actor)) {
            // Alcance global: todas las entidades del tipo, de cualquier árbol.
            return match ($singular) {
                'master' => Master::query()->pluck('id'),
                'banca' => Banca::query()->pluck('id'),
                'grupo' => Grupo::query()->pluck('id'),
                'agencia' => Agencia::query()->pluck('id'),
                'taquilla' => Taquilla::query()->pluck('id'),
                default => $this->denegar('No tienes acceso a la entidad raíz del alcance.'),
            };
        }

        if ($singular === 'master') {
            // El master solo expande su propia entidad; el super_master los
            // masters de su árbol; los roles por debajo de master no tienen
            // este alcance.
            if ($actor->hasRole('banca') || $actor->hasRole('grupo') || $actor->hasRole('agencia')) {
                $this->denegar('No tienes acceso a la entidad raíz del alcance.');
            }

            if ($actor->hasRole('master')) {
                $masterId = $actor->master_entity_id;

                return $masterId === null ? collect() : collect([(int) $masterId]);
            }

            if ($actor->hasRole('super_master')) {
                $superId = $this->superId($actor);

                return $superId === null
                    ? collect()
                    : Master::query()->where('super_master_id', $superId)->pluck('id');
            }

            // Rol ausente o fuera de catálogo: fail-closed (REQ-4).
            $this->denegar('No tienes acceso a la entidad raíz del alcance.');
        }

        if ($singular === 'banca') {
            // Mismo orden efectivo que el `match` original: banca/agencia
            // primero, master después, super_master como rama sin filtro y
            // el override de grupo al final.
            if ($actor->hasRole('banca') || $actor->hasRole('agencia')) {
                return collect([$this->ambito($actor)->bancaId()]);
            }

            if ($actor->hasRole('master')) {
                return $this->bancasDeMaster($actor);
            }

            if ($actor->hasRole('grupo')) {
                return collect([$this->ambito($actor)->bancaId()]);
            }

            if ($actor->hasRole('super_master')) {
                $superId = $this->superId($actor);

                return $superId === null
                    ? collect()
                    : Banca::query()
                        ->whereHas('master', fn ($q) => $q->where('super_master_id', $superId))
                        ->pluck('id');
            }

            // Rol ausente o fuera de catálogo: fail-closed (REQ-4).
            $this->denegar('No tienes acceso a la entidad raíz del alcance.');
        }

        if ($singular === 'grupo') {
            if ($actor->hasRole('super_master')) {
                $superId = $this->superId($actor);

                return $superId === null
                    ? collect()
                    : Grupo::query()
                        ->whereHas('banca.master', fn ($q) => $q->where('super_master_id', $superId))
                        ->pluck('id');
            }

            if ($actor->hasRole('master')) {
                // master ve solo los grupos de las bancas que administra
                $masterIds = $this->bancasDeMaster($actor);

                return $masterIds->isEmpty()
                    ? collect()
                    : Grupo::whereIn('banca_id', $masterIds)->pluck('id');
            }

            if ($actor->hasRole('banca')) {
                return Grupo::where('banca_id', $this->ambito($actor)->bancaId())->pluck('id');
            }

            if ($actor->hasRole('grupo') || $actor->hasRole('agencia')) {
                // El `else` original cubría grupo y agencia (ambos cuelgan
                // de un grupo); agencia no alcanza este endpoint por ruta.
                return collect([$this->ambito($actor)->grupoId()]);
            }

            $this->denegar('No tienes acceso a la entidad raíz del alcance.');
        }

        if ($singular === 'agencia') {
            if ($actor->hasRole('super_master')) {
                $superId = $this->superId($actor);

                return $superId === null
                    ? collect()
                    : Agencia::query()
                        ->whereHas('grupo.banca.master', fn ($q) => $q->where('super_master_id', $superId))
                        ->pluck('id');
            }

            if ($actor->hasRole('master')) {
                $masterIds = $this->bancasDeMaster($actor);

                return $masterIds->isEmpty()
                    ? collect()
                    : Agencia::whereHas('grupo', fn ($q) => $q->whereIn('banca_id', $masterIds))->pluck('id');
            }

            if ($actor->hasRole('banca')) {
                return Agencia::whereHas('grupo', fn ($q) => $q->where('banca_id', $this->ambito($actor)->bancaId()))->pluck('id');
            }

            if ($actor->hasRole('grupo')) {
                return Agencia::where('grupo_id', $this->ambito($actor)->grupoId())->pluck('id');
            }

            if ($actor->hasRole('agencia')) {
                return $this->ambito($actor)->agenciaId() !== null
                    ? collect([(int) $this->ambito($actor)->agenciaId()])
                    : collect();
            }

            $this->denegar('No tienes acceso a la entidad raíz del alcance.');
        }

        // taquilla
        if ($actor->hasRole('super_master')) {
            $superId = $this->superId($actor);

            return $superId === null
                ? collect()
                : Taquilla::query()
                    ->whereHas('grupo.banca.master', fn ($q) => $q->where('super_master_id', $superId))
                    ->pluck('id');
        }

        if ($actor->hasRole('master')) {
            // master ve solo las taquillas de las bancas que administra
            $masterIds = $this->bancasDeMaster($actor);

            return $masterIds->isEmpty()
                ? collect()
                : Taquilla::whereHas('grupo', fn ($q) => $q->whereIn('banca_id', $masterIds))->pluck('id');
        }

        if ($actor->hasRole('banca')) {
            return Taquilla::whereHas('grupo', fn ($q) => $q->where('banca_id', $this->ambito($actor)->bancaId()))->pluck('id');
        }

        if ($actor->hasRole('agencia')) {
            return Taquilla::where('agencia_id', $this->ambito($actor)->agenciaId())->pluck('id');
        }

        if ($actor->hasRole('grupo')) {
            return Taquilla::where('grupo_id', $this->ambito($actor)->grupoId())->pluck('id');
        }

        // Rol ausente o fuera de catálogo: fail-closed (REQ-4).
        $this->denegar('No tienes acceso a la entidad raíz del alcance.');
    }

    /**
     * Bancas que el actor administra como master.
     *
     * @return Collection<int, int>
     */
    public function bancasDeMaster(User $actor): Collection
    {
        return $actor->masterBancaIds();
    }

    /**
     * Denegar con el mecanismo único de la capa: 403 + mensaje exacto.
     */
    public function denegar(string $mensaje): never
    {
        abort(403, $mensaje);
    }

    // -----------------------------------------------------------------
    // Listados por entidad
    // -----------------------------------------------------------------

    private function applyToBancas(Builder $q, User $actor, string $mensaje): Builder
    {
        if ($this->esActorDeSistema($actor)) {
            return $q;
        }

        $rol = $this->primerRol($actor, self::ENTIDADES);

        if ($rol === 'super_master') {
            return $this->aplicarSuperScope($q, $actor, 'master');
        }

        if ($rol === 'master') {
            return $this->aplicarMasterBancaScope($q, $actor, 'id');
        }

        if ($rol === 'banca') {
            if (! $this->ambito($actor)->bancaId()) {
                $this->denegar(self::MENSAJE_SIN_BANCA);
            }

            return $q->where('id', $this->ambito($actor)->bancaId());
        }

        return $this->denegar($mensaje);
    }

    private function applyToGrupos(Builder $q, User $actor, string $mensaje): Builder
    {
        if ($this->esActorDeSistema($actor)) {
            return $q;
        }

        $rol = $this->primerRol($actor, self::ENTIDADES);

        if ($rol === 'super_master') {
            return $this->aplicarSuperScope($q, $actor, 'banca.master');
        }

        if ($rol === 'master') {
            return $this->aplicarMasterBancaScope($q, $actor);
        }

        if ($rol === 'banca') {
            if (! $this->ambito($actor)->bancaId()) {
                $this->denegar(self::MENSAJE_SIN_BANCA);
            }

            return $q->where('banca_id', $this->ambito($actor)->bancaId());
        }

        if ($rol === 'grupo') {
            if (! $this->ambito($actor)->grupoId()) {
                $this->denegar(self::MENSAJE_SIN_GRUPO);
            }

            return $q->where('id', $this->ambito($actor)->grupoId());
        }

        return $this->denegar($mensaje);
    }

    private function applyToAgencias(Builder $q, User $actor, string $mensaje): Builder
    {
        if ($this->esActorDeSistema($actor)) {
            return $q;
        }

        $rol = $this->primerRol($actor, self::ENTIDADES);

        if ($rol === 'super_master') {
            return $this->aplicarSuperScope($q, $actor, 'grupo.banca.master');
        }

        if ($rol === 'master') {
            return $this->aplicarMasterGroupScope($q, $actor);
        }

        if ($rol === 'banca') {
            if (! $this->ambito($actor)->bancaId()) {
                $this->denegar(self::MENSAJE_SIN_BANCA);
            }

            return $q->whereHas(
                'grupo',
                fn (Builder $g) => $g->where('banca_id', $this->ambito($actor)->bancaId())
            );
        }

        if ($rol === 'grupo') {
            if (! $this->ambito($actor)->grupoId()) {
                $this->denegar(self::MENSAJE_SIN_GRUPO);
            }

            return $q->where('grupo_id', $this->ambito($actor)->grupoId());
        }

        if ($rol === 'agencia') {
            if (! $this->ambito($actor)->agenciaId()) {
                $this->denegar(self::MENSAJE_SIN_AGENCIA);
            }

            return $q->whereKey($this->ambito($actor)->agenciaId());
        }

        return $this->denegar($mensaje);
    }

    private function applyToTaquillas(Builder $q, User $actor, string $mensaje): Builder
    {
        if ($this->esActorDeSistema($actor)) {
            return $q;
        }

        $rol = $this->primerRol($actor, self::ENTIDADES);

        if ($rol === 'super_master') {
            return $this->aplicarSuperScope($q, $actor, 'grupo.banca.master');
        }

        if ($rol === 'master') {
            return $this->aplicarMasterGroupScope($q, $actor);
        }

        if ($rol === 'banca') {
            if (! $this->ambito($actor)->bancaId()) {
                $this->denegar(self::MENSAJE_SIN_BANCA);
            }

            return $q->whereHas(
                'grupo',
                fn (Builder $g) => $g->where('banca_id', $this->ambito($actor)->bancaId())
            );
        }

        if ($rol === 'grupo') {
            if (! $this->ambito($actor)->grupoId()) {
                $this->denegar(self::MENSAJE_SIN_GRUPO);
            }

            return $q->where('grupo_id', $this->ambito($actor)->grupoId());
        }

        if ($rol === 'agencia') {
            if (! $this->ambito($actor)->agenciaId()) {
                $this->denegar(self::MENSAJE_SIN_AGENCIA);
            }

            return $q->where('agencia_id', $this->ambito($actor)->agenciaId());
        }

        return $this->denegar($mensaje);
    }

    private function applyToLimites(Builder $q, User $actor, string $mensaje): Builder
    {
        if ($this->esActorDeSistema($actor)) {
            return $q;
        }

        $rol = $this->primerRol($actor, self::LIMITES);

        if ($rol === null) {
            return $this->denegar($mensaje);
        }

        $porTipo = [];

        if ($rol === 'super_master') {
            $superId = $this->superId($actor);

            if ($superId === null) {
                return $this->denegar($mensaje);
            }

            $masters = Master::query()->where('super_master_id', $superId)->pluck('id')->all();
            $bancas = Banca::query()->whereIn('master_id', $masters)->pluck('id')->all();
            $grupos = Grupo::query()->whereIn('banca_id', $bancas)->pluck('id')->all();
            $agencias = Agencia::query()->whereIn('grupo_id', $grupos)->pluck('id')->all();
            $taquillas = Taquilla::query()->whereIn('grupo_id', $grupos)->pluck('id')->all();

            $porTipo = [
                'super_master' => [$superId],
                'master' => $masters,
                'banca' => $bancas,
                'grupo' => $grupos,
                'agencia' => $agencias,
                'taquilla' => $taquillas,
            ];
        } elseif ($rol === 'master') {
            $bancas = $actor->masterBancaIds()->all();
            $grupos = Grupo::query()->whereIn('banca_id', $bancas)->pluck('id')->all();
            $agencias = Agencia::query()->whereIn('grupo_id', $grupos)->pluck('id')->all();
            $taquillas = Taquilla::query()->whereIn('grupo_id', $grupos)->pluck('id')->all();
            $masterId = $actor->master_entity_id;

            $porTipo = [
                'master' => $masterId !== null ? [$masterId] : [],
                'banca' => $bancas,
                'grupo' => $grupos,
                'agencia' => $agencias,
                'taquilla' => $taquillas,
            ];
        } elseif ($rol === 'banca') {
            if ($this->ambito($actor)->bancaId() === null) {
                return $this->denegar($mensaje);
            }

            $grupos = Grupo::query()->where('banca_id', $this->ambito($actor)->bancaId())->pluck('id')->all();
            $agencias = Agencia::query()->whereIn('grupo_id', $grupos)->pluck('id')->all();
            $taquillas = Taquilla::query()->whereIn('grupo_id', $grupos)->pluck('id')->all();

            $porTipo = [
                'banca' => [(int) $this->ambito($actor)->bancaId()],
                'grupo' => $grupos,
                'agencia' => $agencias,
                'taquilla' => $taquillas,
            ];
        } elseif ($rol === 'agencia') {
            if ($this->ambito($actor)->agenciaId() === null) {
                return $this->denegar($mensaje);
            }

            $porTipo = [
                'banca' => $this->ambito($actor)->bancaId() !== null ? [(int) $this->ambito($actor)->bancaId()] : [],
                'grupo' => $this->ambito($actor)->grupoId() !== null ? [(int) $this->ambito($actor)->grupoId()] : [],
                'agencia' => [(int) $this->ambito($actor)->agenciaId()],
                'taquilla' => Taquilla::query()->where('agencia_id', $this->ambito($actor)->agenciaId())->pluck('id')->all(),
            ];
        } elseif ($rol === 'grupo') {
            if ($this->ambito($actor)->grupoId() === null) {
                return $this->denegar($mensaje);
            }

            $porTipo = [
                'banca' => $this->ambito($actor)->bancaId() !== null ? [(int) $this->ambito($actor)->bancaId()] : [],
                'grupo' => [(int) $this->ambito($actor)->grupoId()],
                'agencia' => Agencia::query()->where('grupo_id', $this->ambito($actor)->grupoId())->pluck('id')->all(),
                'taquilla' => Taquilla::query()->where('grupo_id', $this->ambito($actor)->grupoId())->pluck('id')->all(),
            ];
        }

        return $this->whereLimitesPorEntidad($q, $porTipo);
    }

    /**
     * Acotar límites por pares (entidad_tipo, entidad_id) ya resueltos.
     *
     * @param  array<string, array<int, int>>  $porTipo
     */
    private function whereLimitesPorEntidad(Builder $q, array $porTipo): Builder
    {
        $porTipo = array_filter($porTipo, static fn (array $ids): bool => $ids !== []);

        if ($porTipo === []) {
            return $q->whereRaw('1=0');
        }

        return $q->where(function (Builder $query) use ($porTipo): void {
            $primero = true;

            foreach ($porTipo as $tipo => $ids) {
                $metodo = $primero ? 'where' : 'orWhere';
                $query->{$metodo}(function (Builder $sub) use ($tipo, $ids): void {
                    $sub->where('entidad_tipo', $tipo)
                        ->whereIn('entidad_id', array_values(array_unique($ids)));
                });
                $primero = false;
            }
        });
    }

    // -----------------------------------------------------------------
    // Decisión por entidad: visibilidad y gestión
    // -----------------------------------------------------------------

    private function bancaVisible(User $actor, Model $modelo): bool
    {
        if (! $modelo instanceof Banca) {
            return false;
        }

        $rol = $this->primerRol($actor, self::ENTIDADES);

        if ($rol === 'super_master') {
            $superId = $this->superId($actor);

            return $superId !== null
                && (int) $modelo->master?->super_master_id === $superId;
        }

        if ($rol === 'master') {
            return $actor->masterCanAccessBanca((int) $modelo->id);
        }

        // banca / grupo / agencia descienden de la banca; taquilla no tiene nivel banca.
        return in_array($rol, ['banca', 'grupo', 'agencia'], true)
            && $this->ambito($actor)->bancaId() !== null
            && (int) $this->ambito($actor)->bancaId() === (int) $modelo->id;
    }

    private function grupoVisible(User $actor, Model $modelo): bool
    {
        if (! $modelo instanceof Grupo) {
            return false;
        }

        $rol = $this->primerRol($actor, self::ENTIDADES);

        if ($rol === 'super_master') {
            $superId = $this->superId($actor);

            return $superId !== null
                && (int) $modelo->banca?->master?->super_master_id === $superId;
        }

        if ($rol === 'master') {
            return $modelo->banca_id !== null
                && $actor->masterCanAccessBanca((int) $modelo->banca_id);
        }

        if ($rol === 'banca') {
            return $this->ambito($actor)->bancaId() !== null
                && (int) $this->ambito($actor)->bancaId() === (int) $modelo->banca_id;
        }

        if (in_array($rol, ['grupo', 'agencia'], true)) {
            return $this->ambito($actor)->grupoId() !== null
                && (int) $this->ambito($actor)->grupoId() === (int) $modelo->id;
        }

        return false;
    }

    private function agenciaVisible(User $actor, Model $modelo): bool
    {
        if (! $modelo instanceof Agencia) {
            return false;
        }

        $rol = $this->primerRol($actor, self::ENTIDADES);

        if ($rol === 'super_master') {
            $superId = $this->superId($actor);

            return $superId !== null
                && (int) $modelo->grupo?->banca?->master?->super_master_id === $superId;
        }

        if ($rol === 'master') {
            $bancaId = $modelo->grupo?->banca_id;

            return $bancaId !== null && $actor->masterCanAccessBanca((int) $bancaId);
        }

        if ($rol === 'banca') {
            return $this->ambito($actor)->bancaId() !== null
                && (int) $this->ambito($actor)->bancaId() === (int) $modelo->grupo?->banca_id;
        }

        if ($rol === 'grupo') {
            return $this->ambito($actor)->grupoId() !== null
                && (int) $this->ambito($actor)->grupoId() === (int) $modelo->grupo_id;
        }

        if ($rol === 'agencia') {
            return $this->ambito($actor)->agenciaId() !== null
                && (int) $this->ambito($actor)->agenciaId() === (int) $modelo->id;
        }

        return false;
    }

    private function taquillaVisible(User $actor, Model $modelo): bool
    {
        if (! $modelo instanceof Taquilla) {
            return false;
        }

        $rol = $this->primerRol($actor, self::ENTIDADES);

        if ($rol === 'super_master') {
            $superId = $this->superId($actor);

            return $superId !== null
                && (int) $modelo->grupo?->banca?->master?->super_master_id === $superId;
        }

        $bancaId = $modelo->grupo?->banca_id;

        if ($rol === 'master') {
            return $bancaId !== null && $actor->masterCanAccessBanca((int) $bancaId);
        }

        if ($rol === 'banca') {
            return $this->ambito($actor)->bancaId() !== null
                && (int) $this->ambito($actor)->bancaId() === (int) $bancaId;
        }

        if ($rol === 'grupo') {
            return $this->ambito($actor)->grupoId() !== null
                && (int) $this->ambito($actor)->grupoId() === (int) $modelo->grupo_id;
        }

        if ($rol === 'agencia') {
            return $this->ambito($actor)->agenciaId() !== null
                && (int) $this->ambito($actor)->agenciaId() === (int) $modelo->agencia_id;
        }

        if ($rol === 'taquilla') {
            return $this->ambito($actor)->taquillaId() !== null
                && (int) $this->ambito($actor)->taquillaId() === (int) $modelo->id;
        }

        return false;
    }

    private function limiteVisible(User $actor, Model $modelo): bool
    {
        if (! $modelo instanceof JuegoLimite) {
            return false;
        }

        $rol = $this->primerRol($actor, self::LIMITES);

        if ($rol === null) {
            return false;
        }

        // Agencia y grupo conservan la regla de herencia legacy: la agencia ve
        // el límite de su grupo o de su banca; el grupo solo el de su grupo.
        if (in_array($rol, ['agencia', 'grupo'], true)) {
            return $this->limiteVisibleLegacy($actor, $modelo);
        }

        return $this->visibilidadDeRecurso($actor, $modelo)
            ?? $this->limiteVisibleLegacy($actor, $modelo);
    }

    private function limiteVisibleLegacy(User $actor, Model $modelo): bool
    {
        if (! $modelo instanceof JuegoLimite) {
            return false;
        }

        $rol = $this->primerRol($actor, self::LIMITES);

        if ($rol === 'super_master') {
            $superId = $this->superId($actor);

            return $superId !== null
                && (int) $modelo->super_master_id === $superId;
        }

        if ($rol === 'master') {
            if ($modelo->entidad_tipo === 'master') {
                return $actor->master_entity_id !== null
                    && (int) $modelo->entidad_id === (int) $actor->master_entity_id;
            }

            return $modelo->banca_id !== null
                && $actor->masterCanAccessBanca((int) $modelo->banca_id);
        }

        if ($rol === 'banca') {
            return $this->ambito($actor)->bancaId() !== null
                && (int) $this->ambito($actor)->bancaId() === (int) $modelo->banca_id;
        }

        if ($rol === 'agencia') {
            if ($this->ambito($actor)->agenciaId() === null) {
                return false;
            }

            if ($modelo->entidad_tipo === 'agencia') {
                return (int) $modelo->entidad_id === (int) $this->ambito($actor)->agenciaId();
            }

            if ($modelo->taquilla_id !== null) {
                return Taquilla::whereKey($modelo->taquilla_id)
                    ->where('agencia_id', $this->ambito($actor)->agenciaId())
                    ->exists();
            }

            if ($modelo->entidad_tipo === 'grupo') {
                return (int) $modelo->entidad_id === (int) $this->ambito($actor)->grupoId();
            }

            if ($modelo->entidad_tipo === 'banca') {
                return $this->ambito($actor)->bancaId() !== null
                    && (int) $modelo->entidad_id === (int) $this->ambito($actor)->bancaId();
            }

            return false;
        }

        if ($rol === 'grupo') {
            return $this->ambito($actor)->grupoId() !== null
                && (int) $this->ambito($actor)->grupoId() === (int) $modelo->grupo_id;
        }

        return false;
    }

    private function apuestaVisible(User $actor, Model $modelo): bool
    {
        if (! $modelo instanceof Apuesta) {
            return false;
        }

        return $this->visibilidadDeRecurso($actor, $modelo)
            ?? $this->apuestaVisibleLegacy($actor, $modelo);
    }

    private function apuestaVisibleLegacy(User $actor, Model $modelo): bool
    {
        if (! $modelo instanceof Apuesta) {
            return false;
        }

        $rol = $this->primerRol($actor, self::POLICY);

        if ($rol === 'super_master') {
            $superId = $this->superId($actor);

            return $superId !== null
                && (int) $modelo->taquilla?->grupo?->banca?->master?->super_master_id === $superId;
        }

        $taquilla = $modelo->taquilla;

        if (! $taquilla) {
            return false;
        }

        if ($rol === 'taquilla') {
            return $modelo->taquilla_id === $this->ambito($actor)->taquillaId();
        }

        if ($rol === 'agencia') {
            return $this->ambito($actor)->agenciaId() !== null
                && $taquilla->agencia_id === $this->ambito($actor)->agenciaId();
        }

        if ($rol === 'grupo') {
            return $this->ambito($actor)->grupoId() !== null
                && $taquilla->grupo_id === $this->ambito($actor)->grupoId();
        }

        $bancaId = $taquilla->grupo?->banca_id;

        if ($bancaId === null) {
            return false;
        }

        if ($rol === 'banca') {
            return $this->ambito($actor)->bancaId() !== null
                && (int) $bancaId === (int) $this->ambito($actor)->bancaId();
        }

        if ($rol === 'master') {
            return $actor->masterCanAccessBanca((int) $bancaId);
        }

        return false;
    }

    private function ticketVisible(User $actor, Model $modelo): bool
    {
        if (! $modelo instanceof Ticket) {
            return false;
        }

        $rol = $this->primerRol($actor, self::TICKETS);

        // Sin rol no hay árbol: fail-closed (D-03).
        if ($rol === null) {
            return false;
        }

        return $this->visibilidadDeRecurso($actor, $modelo)
            ?? $this->ticketVisibleLegacy($actor, $modelo);
    }

    private function ticketVisibleLegacy(User $actor, Model $modelo): bool
    {
        if (! $modelo instanceof Ticket) {
            return false;
        }

        $rol = $this->primerRol($actor, self::TICKETS);

        if ($rol === null) {
            return false;
        }

        if ($rol === 'super_master') {
            $superId = $this->superId($actor);

            return $superId !== null
                && (int) $modelo->taquilla?->grupo?->banca?->master?->super_master_id === $superId;
        }

        $taquilla = $modelo->taquilla;

        if ($rol === 'taquilla') {
            return $modelo->taquilla_id === $this->ambito($actor)->taquillaId();
        }

        if (! $taquilla) {
            return false;
        }

        if ($rol === 'agencia') {
            return $this->ambito($actor)->agenciaId() !== null
                && (int) $taquilla->agencia_id === (int) $this->ambito($actor)->agenciaId();
        }

        if ($rol === 'grupo') {
            return $this->ambito($actor)->grupoId() !== null
                && $taquilla->grupo_id === $this->ambito($actor)->grupoId();
        }

        if ($rol === 'banca') {
            return $this->ambito($actor)->bancaId() !== null
                && (int) $taquilla->grupo?->banca_id === (int) $this->ambito($actor)->bancaId();
        }

        $bancaId = $taquilla->grupo?->banca_id;

        return $bancaId !== null && $actor->masterCanAccessBanca((int) $bancaId);
    }

    private function cierreVisible(User $actor, Model $modelo): bool
    {
        if (! $modelo instanceof CierreCaja) {
            return false;
        }

        return $this->visibilidadDeRecurso($actor, $modelo)
            ?? $this->cierreVisibleLegacy($actor, $modelo);
    }

    private function cierreVisibleLegacy(User $actor, Model $modelo): bool
    {
        if (! $modelo instanceof CierreCaja) {
            return false;
        }

        $rol = $this->primerRol($actor, self::ENTIDADES);

        if ($rol === 'super_master') {
            $superId = $this->superId($actor);

            return $superId !== null
                && (int) $modelo->taquilla?->grupo?->banca?->master?->super_master_id === $superId;
        }

        $taquilla = $modelo->taquilla;

        if (! $taquilla) {
            return false;
        }

        $bancaId = $taquilla->grupo?->banca_id;

        if ($rol === 'master') {
            return $bancaId !== null && $actor->masterCanAccessBanca((int) $bancaId);
        }

        if ($rol === 'banca') {
            return $this->ambito($actor)->bancaId() !== null
                && (int) $this->ambito($actor)->bancaId() === (int) $bancaId;
        }

        if ($rol === 'grupo') {
            return $this->ambito($actor)->grupoId() !== null
                && (int) $this->ambito($actor)->grupoId() === (int) $taquilla->grupo_id;
        }

        if ($rol === 'agencia') {
            return $this->ambito($actor)->agenciaId() !== null
                && (int) $this->ambito($actor)->agenciaId() === (int) $taquilla->agencia_id;
        }

        if ($rol === 'taquilla') {
            return $this->ambito($actor)->taquillaId() !== null
                && (int) $this->ambito($actor)->taquillaId() === (int) $modelo->taquilla_id;
        }

        return false;
    }

    // -----------------------------------------------------------------
    // Gestión por entidad
    // -----------------------------------------------------------------

    private function puedeGestionarBanca(User $actor, Model $modelo): bool
    {
        if (! $modelo instanceof Banca) {
            return false;
        }

        if ($actor->hasRole('super_master')) {
            $superId = $this->superId($actor);

            return $superId !== null
                && (int) $modelo->master?->super_master_id === $superId;
        }

        // La banca sin operador conserva la autogestión de su propia ficha
        // mientras dure el strangler (F4 crea el operador al alta).
        if ($actor->hasRole('banca')) {
            return $this->ambito($actor)->bancaId() !== null
                && (int) $this->ambito($actor)->bancaId() === (int) $modelo->id;
        }

        return $actor->hasRole('master') && $actor->masterCanAccessBanca((int) $modelo->id);
    }

    private function puedeGestionarGrupo(User $actor, Model $modelo): bool
    {
        if (! $modelo instanceof Grupo) {
            return false;
        }

        $rol = $this->primerRol($actor, self::ENTIDADES);
        $superId = $this->superId($actor);

        return match ($rol) {
            'super_master' => $superId !== null
                && (int) $modelo->banca?->master?->super_master_id === $superId,
            'master' => $modelo->banca_id !== null
                && $actor->masterCanAccessBanca((int) $modelo->banca_id),
            'banca' => $this->ambito($actor)->bancaId() !== null
                && (int) $this->ambito($actor)->bancaId() === (int) $modelo->banca_id,
            'grupo' => $this->ambito($actor)->grupoId() !== null
                && (int) $this->ambito($actor)->grupoId() === (int) $modelo->id,
            default => false,
        };
    }

    private function puedeGestionarAgencia(User $actor, Model $modelo): bool
    {
        if (! $modelo instanceof Agencia) {
            return false;
        }

        $rol = $this->primerRol($actor, self::ENTIDADES);
        $bancaId = $modelo->grupo?->banca_id;
        $superId = $this->superId($actor);

        return match ($rol) {
            'super_master' => $superId !== null
                && (int) $modelo->grupo?->banca?->master?->super_master_id === $superId,
            'master' => $bancaId !== null && $actor->masterCanAccessBanca((int) $bancaId),
            'banca' => $this->ambito($actor)->bancaId() !== null
                && (int) $this->ambito($actor)->bancaId() === (int) $bancaId,
            'grupo' => $this->ambito($actor)->grupoId() !== null
                && (int) $this->ambito($actor)->grupoId() === (int) $modelo->grupo_id,
            'agencia' => $this->ambito($actor)->agenciaId() !== null
                && (int) $this->ambito($actor)->agenciaId() === (int) $modelo->id,
            default => false,
        };
    }

    private function puedeGestionarTaquilla(User $actor, Model $modelo): bool
    {
        if (! $modelo instanceof Taquilla) {
            return false;
        }

        $rol = $this->primerRol($actor, self::ENTIDADES);
        $bancaId = $modelo->grupo?->banca_id;

        if ($rol === 'super_master') {
            $superId = $this->superId($actor);

            return $superId !== null
                && (int) $modelo->grupo?->banca?->master?->super_master_id === $superId;
        }

        if ($rol === 'master') {
            return $bancaId !== null && $actor->masterCanAccessBanca((int) $bancaId);
        }

        if ($rol === 'banca') {
            return $this->ambito($actor)->bancaId() !== null
                && (int) $this->ambito($actor)->bancaId() === (int) $bancaId;
        }

        if ($rol === 'grupo') {
            return $this->ambito($actor)->grupoId() !== null
                && (int) $this->ambito($actor)->grupoId() === (int) $modelo->grupo_id;
        }

        if ($rol === 'agencia') {
            if ($this->ambito($actor)->agenciaId() === null) {
                return false;
            }

            // Gestión: solo la agencia dueña de la taquilla. La variante
            // agencia→grupo queda reservada a `puedeOperarTaquilla` (lectura/
            // operación); usarla para escribir ampliaría el alcance de #84.
            return (int) $this->ambito($actor)->agenciaId() === (int) $modelo->agencia_id;
        }

        return false;
    }

    private function puedeGestionarLimite(User $actor, Model $modelo): bool
    {
        if (! $modelo instanceof JuegoLimite) {
            return false;
        }

        $rol = $this->primerRol($actor, self::LIMITES);

        if ($rol === 'super_master') {
            $superId = $this->superId($actor);

            return $superId !== null
                && (int) $modelo->super_master_id === $superId;
        }

        if ($rol === 'master') {
            if ($modelo->entidad_tipo === 'master') {
                return $actor->master_entity_id !== null
                    && (int) $modelo->entidad_id === (int) $actor->master_entity_id;
            }

            return $modelo->banca_id !== null
                && $actor->masterCanAccessBanca((int) $modelo->banca_id);
        }

        if ($rol === 'banca') {
            return $this->ambito($actor)->bancaId() !== null
                && (int) $this->ambito($actor)->bancaId() === (int) $modelo->banca_id;
        }

        if ($rol === 'grupo') {
            return $this->ambito($actor)->bancaId() !== null
                && $this->ambito($actor)->grupoId() !== null
                && (int) $this->ambito($actor)->bancaId() === (int) $modelo->banca_id
                && (int) $this->ambito($actor)->grupoId() === (int) $modelo->grupo_id;
        }

        if ($rol === 'agencia') {
            return $this->ambito($actor)->agenciaId() !== null
                && in_array($modelo->entidad_tipo, ['agencia', 'taquilla'], true)
                && $modelo->agencia_id !== null
                && (int) $modelo->agencia_id === (int) $this->ambito($actor)->agenciaId();
        }

        return false;
    }

    // -----------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------

    /**
     * Primer rol del actor en el orden de precedencia del contrato.
     *
     * @param  array<int, string>  $roles
     */
    private function primerRol(User $actor, array $roles): ?string
    {
        foreach ($roles as $rol) {
            if ($actor->hasRole($rol)) {
                return $rol;
            }
        }

        return null;
    }

    private function aplicarMasterChainScope(Builder $q, User $actor): Builder
    {
        $actor->masterBancaChainScope()($q);

        return $q;
    }

    private function aplicarMasterBancaScope(Builder $q, User $actor, string $column = 'banca_id'): Builder
    {
        $actor->masterBancaScope($column)($q);

        return $q;
    }

    private function aplicarMasterGroupScope(Builder $q, User $actor): Builder
    {
        $actor->masterBancaGroupScope()($q);

        return $q;
    }
}
