<?php

namespace App\Policies;

use App\Models\Agencia;
use App\Models\Banca;
use App\Models\Grupo;
use App\Models\Master;
use App\Models\SuperMaster;
use App\Models\Taquilla;
use App\Models\User;
use App\Support\Scope\AlcanceService;
use Lotto\Kernel\Identidad\Domain\Rol;

/**
 * Autorización jerárquica única para el CRUD de usuarios.
 *
 * Matriz (issue #84 + D-01): un rol solo gestiona su subárbol actual,
 * siempre de rango estrictamente menor. `created_by` es auditoría, no un
 * grant de acceso. Pares y
 * superiores quedan prohibidos. El `super_master` es intocable para el
 * borrado y su rol nunca se reescribe. Desde D-02 el `super_master` también
 * se acota a su árbol: no conserva un bypass global.
 */
class UserPolicy
{
    public function __construct(
        private readonly AlcanceService $alcance,
    ) {}

    public function view(User $actor, User $target): bool
    {
        // La ficha propia siempre se puede leer (incluye taquilla).
        if ($actor->id === $target->id) {
            return true;
        }

        if ($this->alcance->esActorDeSistema($actor)) {
            // Otro principal de sistema se puede ver; sobre un usuario de
            // negocio manda la decisión pura y, sin nodo resoluble, es
            // fail-closed.
            return $target->hasRole('system_admin')
                || ($this->alcance->usuarioEnSubarbol($actor, $target) ?? false);
        }

        return $this->canManageTarget($actor, $target);
    }

    public function update(User $actor, User $target): bool
    {
        // Autoedición permitida para todos salvo taquilla (matriz: solo
        // lectura de su propio usuario).
        if ($actor->id === $target->id) {
            return ! $actor->hasRole('taquilla');
        }

        if ($this->alcance->esActorDeSistema($actor)) {
            // Un principal de sistema ajeno es intocable por HTTP: ni
            // credenciales ni atributos. Sobre un usuario de negocio manda la
            // decisión pura y, sin nodo resoluble, es fail-closed.
            if ($target->hasRole('system_admin')) {
                return false;
            }

            return $this->alcance->usuarioEnSubarbol($actor, $target) ?? false;
        }

        return $this->canManageTarget($actor, $target);
    }

    /**
     * ¿El actor puede desactivar al usuario destino?
     *
     * Nadie desactiva a un super_master por HTTP, tampoco él mismo: la
     * recuperación de un super_master inactivo es por provisioning CLI. La
     * denegación usa el mismo criterio que el borrado (`hasRole`). Un principal
     * de sistema corre la misma suerte: desactivarlo por HTTP lo dejaría fuera
     * del panel sin vía de recuperación. Para el resto de los usuarios la
     * respuesta es la de `update`: esta ability no concede ni quita permisos
     * sobre usuarios que no son super_master ni principales de sistema.
     */
    public function deactivate(User $actor, User $target): bool
    {
        if ($target->hasRole('super_master') || $target->hasRole('system_admin')) {
            return false;
        }

        return $this->update($actor, $target);
    }

    public function delete(User $actor, User $target): bool
    {
        // Nadie borra a un super_master (incluido otro super_master) ni a un
        // principal de sistema.
        if ($target->hasRole('super_master') || $target->hasRole('system_admin')) {
            return false;
        }

        // Nadie se borra a sí mismo.
        if ($actor->id === $target->id) {
            return false;
        }

        if ($this->alcance->esActorDeSistema($actor)) {
            return $this->alcance->usuarioEnSubarbol($actor, $target) ?? false;
        }

        return $this->canManageTarget($actor, $target);
    }

    /**
     * ¿El actor puede crear un usuario nuevo con este rol y estos vínculos?
     */
    public function canCreate(User $actor, string $role, array $data): bool
    {
        if ($this->alcance->esActorDeSistema($actor)) {
            return $this->sistemaPuedeCrear($actor, $role, $data, null);
        }

        $rank = $this->roleRank($role);

        if ($rank === null) {
            return false;
        }

        $actorRank = $this->roleRank($actor->primaryRole());

        // Solo rangos estrictamente menores: sin pares ni superiores.
        if ($actorRank === null || $rank >= $actorRank) {
            return false;
        }

        $decision = $this->decisionPoliticaCreacion($actor, $role, $data, null);

        if ($decision !== null) {
            return $decision;
        }

        // Un master no lleva vínculos de entidad en `users` (su vínculo
        // es el operador de su entidad `masters`), y solo puede crearlo un
        // super con operador activo y entidad `SuperMaster` propia: sin
        // operador no hay árbol y el alta queda fail-closed.
        if ($role === Rol::Master->value) {
            return $this->superIdOf($actor) !== null && ! $this->hasEntityBinding($data);
        }

        return $this->bindingWithinScopeLegacy($actor, $data, null);
    }

    /**
     * ¿El actor puede asignar este rol/vínculos a un usuario (nuevo o
     * existente)? Impide autopromoción, pares, superiores y mover a un
     * usuario fuera del subárbol del actor.
     */
    public function canAssign(User $actor, string $role, array $data, ?User $target = null): bool
    {
        if ($this->alcance->esActorDeSistema($actor)) {
            return $this->sistemaPuedeCrear($actor, $role, $data, $target);
        }

        $rank = $this->roleRank($role);

        if ($rank === null) {
            return false;
        }

        // Un super_master nunca cambia de rol.
        if ($target !== null && $target->hasRole('super_master')) {
            return false;
        }

        $actorRank = $this->roleRank($actor->primaryRole());

        // Sin rol igual o superior al del actor.
        if ($actorRank === null || $rank >= $actorRank) {
            return false;
        }

        $decision = $this->decisionPoliticaCreacion($actor, $role, $data, $target);

        if ($decision !== null) {
            return $decision;
        }

        return $this->bindingWithinScopeLegacy($actor, $data, $target);
    }

    /**
     * Alcance común de view/update/delete sobre un usuario existente.
     */
    private function canManageTarget(User $actor, User $target): bool
    {
        $actorRank = $this->roleRank($actor->primaryRole());
        $targetRank = $this->roleRank($target->primaryRole());

        if ($actorRank === null || $targetRank === null) {
            return false;
        }

        // Solo rangos estrictamente menores: pares y superiores prohibidos.
        if ($targetRank >= $actorRank) {
            return false;
        }

        // Subárbol de la entidad del actor o un usuario creado por él.
        $subarbol = $this->alcance->usuarioEnSubarbol($actor, $target);

        if ($subarbol !== null) {
            return $subarbol;
        }

        return $this->isWithinSubtreeLegacy($actor, $target);
    }

    /**
     * ¿El usuario cuelga del subárbol de la entidad del actor?
     */
    private function isWithinSubtreeLegacy(User $actor, User $target): bool
    {
        if ($actor->hasRole('super_master')) {
            return $this->superCanAccessTarget($actor, $target);
        }

        if ($actor->hasRole('master')) {
            $bancaId = $this->bancaIdOf($target);

            return $bancaId !== null && $actor->masterCanAccessBanca($bancaId);
        }

        if ($actor->hasRole('banca')) {
            return $actor->banca_id !== null
                && $this->bancaIdOf($target) === (int) $actor->banca_id;
        }

        if ($actor->hasRole('grupo')) {
            return $actor->grupo_id !== null
                && $this->grupoIdOf($target) === (int) $actor->grupo_id;
        }

        if ($actor->hasRole('agencia')) {
            return $actor->agencia_id !== null
                && $this->agenciaIdOf($target) === (int) $actor->agencia_id;
        }

        // Taquilla no administra subárbol alguno.
        return false;
    }

    /**
     * Rama del actor de sistema para crear o asignar un usuario de negocio.
     *
     * El alta de un principal de sistema y la de un master (cuyo super destino
     * no viaja en el payload) siguen siendo solo por provisioning CLI: acá se
     * deniegan. Para el resto de los roles de negocio manda la decisión pura
     * sobre el padre efectivo y, sin padre resoluble, es fail-closed.
     */
    private function sistemaPuedeCrear(User $actor, string $role, array $data, ?User $target): bool
    {
        $rol = Rol::tryFrom($role);

        if ($rol === null || $rol === Rol::SuperMaster || $rol === Rol::Master) {
            return false;
        }

        // Un principal de sistema no se vincula a una entidad del árbol, y un
        // super_master conserva su rol y sus vínculos.
        if ($target !== null && ($target->hasRole('system_admin') || $target->hasRole('super_master'))) {
            return false;
        }

        return $this->alcance->puedeCrearPara($actor, $rol, $data, $target) ?? false;
    }

    /**
     * Decisión del kernel para crear/asignar un rol bajo el padre efectivo.
     *
     * Devuelve null cuando la regla no aplica o la cadena no se puede resolver;
     * el caller usa el fallback legacy.
     */
    private function decisionPoliticaCreacion(User $actor, string $role, array $data, ?User $target): ?bool
    {
        $rol = Rol::tryFrom($role);

        if ($rol === null || $rol === Rol::Master || $rol === Rol::SuperMaster) {
            return null;
        }

        return $this->alcance->puedeCrearPara($actor, $rol, $data, $target);
    }

    /**
     * ¿Los vínculos resultantes caen dentro del subárbol del actor?
     */
    private function bindingWithinScopeLegacy(User $actor, array $data, ?User $target): bool
    {
        if ($actor->hasRole('super_master')) {
            return $this->superCanAccessBindings($actor, $data, $target);
        }

        $bancaId = $this->bindingValue($data, 'banca_id', $target, fn (User $u) => $this->bancaIdOf($u));
        $grupoId = $this->bindingValue($data, 'grupo_id', $target, fn (User $u) => $this->grupoIdOf($u));
        $agenciaId = $this->bindingValue($data, 'agencia_id', $target, fn (User $u) => $this->agenciaIdOf($u));

        if ($actor->hasRole('master')) {
            return $bancaId !== null && $actor->masterCanAccessBanca((int) $bancaId);
        }

        if ($actor->hasRole('banca')) {
            return $actor->banca_id !== null && $bancaId === (int) $actor->banca_id;
        }

        if ($actor->hasRole('grupo')) {
            return $actor->grupo_id !== null && $grupoId === (int) $actor->grupo_id;
        }

        if ($actor->hasRole('agencia')) {
            return $actor->agencia_id !== null && $agenciaId === (int) $actor->agencia_id;
        }

        return false;
    }

    /**
     * Valor efectivo de un vínculo: el enviado si la clave existe, si no el
     * del usuario existente (resuelto por cadena).
     */
    private function bindingValue(array $data, string $key, ?User $target, callable $resolver): ?int
    {
        if (array_key_exists($key, $data)) {
            return $data[$key] !== null ? (int) $data[$key] : null;
        }

        return $target !== null ? $resolver($target) : null;
    }

    /**
     * ¿El alta trae algún vínculo de entidad en `users`?
     *
     * @param  array<string, mixed>  $data
     */
    private function hasEntityBinding(array $data): bool
    {
        foreach (['banca_id', 'grupo_id', 'agencia_id', 'taquilla_id'] as $key) {
            if (($data[$key] ?? null) !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * Id del nodo `SuperMaster` del actor, o null si no es un super con
     * operador activo. Sin operador no hay árbol y el alcance es vacío.
     */
    private function superIdOf(User $actor): ?int
    {
        if (! $actor->hasRole('super_master')) {
            return null;
        }

        $entidad = $actor->operador?->entidad;

        return $entidad instanceof SuperMaster ? (int) $entidad->id : null;
    }

    /**
     * ¿El usuario cuelga del árbol del super?
     */
    private function superCanAccessTarget(User $actor, User $target): bool
    {
        $superId = $this->superIdOf($actor);

        if ($superId === null) {
            return false;
        }

        $entidad = $target->operador?->entidad;

        if ($entidad instanceof Master) {
            return (int) $entidad->super_master_id === $superId;
        }

        if ($entidad instanceof SuperMaster) {
            return (int) $entidad->id === $superId;
        }

        $bancaId = $this->bancaIdOf($target);

        return $bancaId !== null
            && Banca::query()
                ->whereKey($bancaId)
                ->whereHas('master', fn ($q) => $q->where('super_master_id', $superId))
                ->exists();
    }

    /**
     * ¿Los vínculos del alta/edición caen dentro del árbol del super?
     *
     * @param  array<string, mixed>  $data
     */
    private function superCanAccessBindings(User $actor, array $data, ?User $target): bool
    {
        $superId = $this->superIdOf($actor);

        if ($superId === null) {
            return false;
        }

        $bancaId = $this->bindingValue($data, 'banca_id', $target, fn (User $u) => $this->bancaIdOf($u));

        if ($bancaId !== null) {
            return Banca::query()
                ->whereKey($bancaId)
                ->whereHas('master', fn ($q) => $q->where('super_master_id', $superId))
                ->exists();
        }

        $grupoId = $this->bindingValue($data, 'grupo_id', $target, fn (User $u) => $this->grupoIdOf($u));

        if ($grupoId !== null) {
            return Grupo::query()
                ->whereKey($grupoId)
                ->whereHas('banca.master', fn ($q) => $q->where('super_master_id', $superId))
                ->exists();
        }

        $agenciaId = $this->bindingValue($data, 'agencia_id', $target, fn (User $u) => $this->agenciaIdOf($u));

        if ($agenciaId !== null) {
            return Agencia::query()
                ->whereKey($agenciaId)
                ->whereHas('grupo.banca.master', fn ($q) => $q->where('super_master_id', $superId))
                ->exists();
        }

        $taquillaId = $this->bindingValue(
            $data,
            'taquilla_id',
            $target,
            fn (User $u) => $u->taquilla_id !== null ? (int) $u->taquilla_id : null,
        );

        if ($taquillaId !== null) {
            return Taquilla::query()
                ->whereKey($taquillaId)
                ->whereHas('grupo.banca.master', fn ($q) => $q->where('super_master_id', $superId))
                ->exists();
        }

        // Un usuario master no lleva vínculo de entidad: se resuelve por su
        // operador, si existe.
        $entidad = $target?->operador?->entidad;

        return $entidad instanceof Master
            && (int) $entidad->super_master_id === $superId;
    }

    private function bancaIdOf(User $user): ?int
    {
        if ($user->banca_id !== null) {
            return (int) $user->banca_id;
        }

        if ($user->grupo_id !== null) {
            $bancaId = $user->grupo?->banca_id;

            return $bancaId !== null ? (int) $bancaId : null;
        }

        if ($user->agencia_id !== null) {
            $bancaId = $user->agencia?->grupo?->banca_id;

            return $bancaId !== null ? (int) $bancaId : null;
        }

        if ($user->taquilla_id !== null) {
            $bancaId = $user->taquilla?->grupo?->banca_id;

            return $bancaId !== null ? (int) $bancaId : null;
        }

        return null;
    }

    private function grupoIdOf(User $user): ?int
    {
        if ($user->grupo_id !== null) {
            return (int) $user->grupo_id;
        }

        if ($user->agencia_id !== null) {
            $grupoId = $user->agencia?->grupo_id;

            return $grupoId !== null ? (int) $grupoId : null;
        }

        if ($user->taquilla_id !== null) {
            $grupoId = $user->taquilla?->grupo_id;

            return $grupoId !== null ? (int) $grupoId : null;
        }

        return null;
    }

    private function agenciaIdOf(User $user): ?int
    {
        if ($user->agencia_id !== null) {
            return (int) $user->agencia_id;
        }

        if ($user->taquilla_id !== null) {
            $agenciaId = $user->taquilla?->agencia_id;

            return $agenciaId !== null ? (int) $agenciaId : null;
        }

        return null;
    }

    private function roleRank(?string $role): ?int
    {
        if ($role === null) {
            return null;
        }

        try {
            return Rol::desde($role)->nivel()->jerarquia();
        } catch (\ValueError) {
            return null;
        }
    }
}
