<?php

namespace Lotto\KernelLaravel\Persistencia;

use App\Models\Agencia;
use App\Models\Banca;
use App\Models\Grupo;
use App\Models\Master;
use App\Models\SuperMaster;
use App\Models\Taquilla;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Lotto\Kernel\Identidad\Domain\Nivel;
use Lotto\Kernel\Identidad\Domain\Rol;
use Lotto\Kernel\Jerarquia\Domain\Actor;
use Lotto\Kernel\Jerarquia\Domain\NodoId;

/**
 * Traduce un usuario Eloquent al `Actor` puro del kernel.
 *
 * Las raíces del actor son el nodo de su propia entidad (el operador activo):
 * un master usa su entidad master, una banca su banca, etc. Si no tiene
 * operador activo, el actor queda sin raíces y su alcance es vacío.
 */
final class ResolverActor
{
    public function para(User $user): Actor
    {
        if ($user->hasRole('system_admin')) {
            return Actor::sistema($user->id);
        }

        $codigoRol = $user->primaryRole();

        if ($codigoRol === null) {
            throw new \RuntimeException('El usuario no tiene un rol de negocio.');
        }

        $rol = Rol::tryFrom($codigoRol);

        if ($rol === null) {
            throw new \RuntimeException("El rol '{$codigoRol}' no pertenece al catálogo de negocio.");
        }

        $nivel = $rol->nivel();
        $nodo = $this->nodoDelOperador($user);

        if ($nodo !== null && $nodo->nivel !== $nivel) {
            throw new \RuntimeException(
                "El operador del usuario {$user->id} es {$nodo->nivel->value} y su rol es {$rol->value}."
            );
        }

        return Actor::negocio($user->id, $rol, $nivel, ...($nodo !== null ? [$nodo] : []));
    }

    private function nodoDelOperador(User $user): ?NodoId
    {
        $entidad = $user->operador?->entidad;

        if (! $entidad instanceof Model) {
            return null;
        }

        return match (true) {
            $entidad instanceof SuperMaster => new NodoId(Nivel::SuperMaster, $entidad->id),
            $entidad instanceof Master => new NodoId(Nivel::Master, $entidad->id),
            $entidad instanceof Banca => new NodoId(Nivel::Banca, $entidad->id),
            $entidad instanceof Grupo => new NodoId(Nivel::Grupo, $entidad->id),
            $entidad instanceof Agencia => new NodoId(Nivel::Agencia, $entidad->id),
            $entidad instanceof Taquilla => new NodoId(Nivel::Taquilla, $entidad->id),
            default => null,
        };
    }
}
