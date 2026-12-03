<?php

namespace Lotto\Kernel\Jerarquia\Domain;

use Lotto\Kernel\Identidad\Domain\Nivel;
use Lotto\Kernel\Identidad\Domain\Rol;
use Lotto\Kernel\Identidad\Domain\TipoActor;

/**
 * Actor de autorización.
 *
 * Un actor de negocio tiene rol, nivel y raíces efectivas: los nodos propios
 * desde los que se calcula su alcance (mismo nivel que su rol). El principal
 * de sistema no tiene rol de negocio ni raíces y es el único con alcance global.
 */
final readonly class Actor
{
    /**
     * @param  NodoId[]  $raices
     */
    public function __construct(
        public int $usuarioId,
        public TipoActor $tipo,
        public ?Rol $rol = null,
        public ?Nivel $nivel = null,
        public array $raices = [],
    ) {
        if ($usuarioId <= 0) {
            throw new \InvalidArgumentException('El id de usuario del actor debe ser mayor que cero.');
        }

        if ($tipo === TipoActor::Sistema) {
            if ($rol !== null || $nivel !== null || $raices !== []) {
                throw new \InvalidArgumentException('Un actor de sistema no tiene rol, nivel ni raíces.');
            }

            return;
        }

        if ($rol === null || $nivel === null) {
            throw new \InvalidArgumentException('Un actor de negocio requiere rol y nivel.');
        }

        if ($rol->nivel() !== $nivel) {
            throw new \InvalidArgumentException('El nivel del actor no corresponde a su rol.');
        }

        foreach ($raices as $raiz) {
            if (! $raiz instanceof NodoId) {
                throw new \InvalidArgumentException('Las raíces del actor solo aceptan NodoId.');
            }

            if ($raiz->nivel !== $nivel) {
                throw new \InvalidArgumentException('Las raíces efectivas del actor deben ser de su mismo nivel.');
            }
        }
    }

    public static function sistema(int $usuarioId): self
    {
        return new self($usuarioId, TipoActor::Sistema);
    }

    public static function negocio(int $usuarioId, Rol $rol, Nivel $nivel, NodoId ...$raices): self
    {
        return new self($usuarioId, TipoActor::Negocio, $rol, $nivel, $raices);
    }

    public function esSistema(): bool
    {
        return $this->tipo === TipoActor::Sistema;
    }

    public function esNegocio(): bool
    {
        return $this->tipo === TipoActor::Negocio;
    }

    /**
     * @return NodoId[]
     */
    public function raices(): array
    {
        return $this->raices;
    }
}
