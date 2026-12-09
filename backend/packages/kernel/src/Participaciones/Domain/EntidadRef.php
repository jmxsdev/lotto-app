<?php

namespace Lotto\Kernel\Participaciones\Domain;

use InvalidArgumentException;

/**
 * Referencia a una entidad del árbol, sin depender del modelo Eloquent.
 */
final readonly class EntidadRef
{
    public function __construct(
        public string $tipo,
        public int $id,
    ) {
        if (trim($tipo) === '' || $id <= 0) {
            throw new InvalidArgumentException('La entidad debe tener tipo e id válidos.');
        }
    }

    public function clave(): string
    {
        return $this->tipo.':'.$this->id;
    }

    public function igualA(self $otra): bool
    {
        return $this->tipo === $otra->tipo && $this->id === $otra->id;
    }
}
