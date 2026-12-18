<?php

namespace Lotto\KernelLaravel\Auth;

use App\Models\User;
use Laravel\Sanctum\PersonalAccessToken;
use Lotto\Kernel\Jerarquia\Domain\Actor;
use Lotto\KernelLaravel\Persistencia\ResolverActor;

/**
 * Resuelve el `Actor` del kernel desde un token de acceso personal de Sanctum.
 *
 * Fail-closed: si el token no pertenece a un usuario, o si el usuario no se
 * puede traducir a un actor, la excepción se propaga y el llamador no recibe
 * actor. Traducir esa excepción a una respuesta HTTP es trabajo del
 * controlador, no del adaptador.
 */
final class ResolverActorDesdeToken
{
    public function __construct(private readonly ResolverActor $resolverActor) {}

    public function desde(PersonalAccessToken $token): Actor
    {
        $tokenable = $token->tokenable;

        if (! $tokenable instanceof User) {
            throw new \RuntimeException('El token no pertenece a un usuario.');
        }

        return $this->resolverActor->para($tokenable);
    }
}
