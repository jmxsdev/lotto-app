<?php

namespace App\Policies;

use App\Models\Banca;
use App\Models\User;
use App\Support\Scope\AlcanceService;

/**
 * Autorización de banca (issue #85): delega el alcance en `AlcanceService`.
 *
 * `viewAny` solo valida el contrato de listado (`ENTIDADES`); el filtrado de
 * filas lo aplica el controller con `applyToEntidades`.
 */
class BancaPolicy
{
    public function __construct(
        private readonly AlcanceService $alcance,
    ) {}

    public function viewAny(User $actor): bool
    {
        // El principal de sistema lista cualquier árbol: su alcance es global.
        return $actor->hasAnyRole(AlcanceService::ENTIDADES)
            || $this->alcance->esActorDeSistema($actor);
    }

    public function view(User $actor, Banca $banca): bool
    {
        return $this->alcance->alcanceDeEntidad($actor, 'banca', $banca);
    }

    public function update(User $actor, Banca $banca): bool
    {
        return $this->alcance->puedeGestionar($actor, 'banca', $banca);
    }

    public function delete(User $actor, Banca $banca): bool
    {
        return $this->alcance->puedeGestionar($actor, 'banca', $banca);
    }
}
