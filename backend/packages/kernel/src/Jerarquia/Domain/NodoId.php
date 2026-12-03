<?php

namespace Lotto\Kernel\Jerarquia\Domain;

use Lotto\Kernel\Identidad\Domain\Nivel;

/**
 * Identidad de un nodo de la jerarquía: nivel + id de la entidad.
 */
final readonly class NodoId
{
    public function __construct(
        public Nivel $nivel,
        public int $id,
    ) {
        if ($id <= 0) {
            throw new \InvalidArgumentException('El id del nodo debe ser mayor que cero.');
        }
    }

    public function es(self $otro): bool
    {
        return $this->nivel === $otro->nivel && $this->id === $otro->id;
    }

    public function __toString(): string
    {
        return $this->nivel->value.':'.$this->id;
    }
}
