<?php

namespace Lotto\Kernel\Jerarquia\Domain;

use Lotto\Kernel\Identidad\Domain\Nivel;

/**
 * Nodo de la jerarquía con su padre y estado.
 *
 * INV-H7: solo `super_master` puede ser raíz; cualquier otro nivel debe tener
 * un padre del nivel inmediatamente superior (INV-H4).
 */
final readonly class NodoJerarquico
{
    public function __construct(
        public NodoId $id,
        public ?NodoId $padre = null,
        public bool $activo = true,
    ) {
        if ($padre === null && $id->nivel !== Nivel::SuperMaster) {
            throw new \InvalidArgumentException('Solo super_master puede ser raíz.');
        }

        if ($padre !== null && $padre->nivel !== $id->nivel->padre()) {
            throw new \InvalidArgumentException('El padre no corresponde al nivel del nodo.');
        }
    }

    public function nivel(): Nivel
    {
        return $this->id->nivel;
    }

    public function esRaiz(): bool
    {
        return $this->padre === null;
    }

    public function esActivo(): bool
    {
        return $this->activo;
    }
}
