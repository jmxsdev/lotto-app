<?php

namespace Lotto\Kernel\Jerarquia\Domain;

/**
 * Nodo de la jerarquía con su padre y estado.
 */
final readonly class NodoJerarquico
{
    public function __construct(
        public NodoId $id,
        public ?NodoId $padre = null,
        public bool $activo = true,
    ) {}

    public function esRaiz(): bool
    {
        return $this->padre === null;
    }

    public function esActivo(): bool
    {
        return $this->activo;
    }
}
