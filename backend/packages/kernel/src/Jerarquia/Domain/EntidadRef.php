<?php

namespace Lotto\Kernel\Jerarquia\Domain;

use InvalidArgumentException;
use Lotto\Kernel\Identidad\Domain\Nivel;

/**
 * Referencia a una entidad del árbol, sin depender del modelo Eloquent.
 *
 * Vive en Jerarquía porque es identidad y navegación de nodo, no un
 * concepto de reparto: lo consumen Participaciones, Clave Operativa y
 * los adaptadores de la app.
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

    /**
     * Nivel jerárquico del nodo, o null si el tipo no es un nivel conocido.
     */
    public function nivel(): ?Nivel
    {
        return Nivel::tryFrom($this->tipo);
    }
}
