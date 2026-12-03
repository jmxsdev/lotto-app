<?php

namespace Lotto\Kernel\Jerarquia\Domain;

use Lotto\Kernel\Identidad\Domain\Nivel;

/**
 * Nodo de la jerarquía con su padre, estado y cadena de ancestros.
 *
 * INV-H7: solo `super_master` puede ser raíz; cualquier otro nivel debe tener
 * un padre del nivel inmediatamente superior (INV-H4). La cadena de ancestros
 * es opcional, pero si se provee debe terminar en el padre inmediato.
 */
final readonly class NodoJerarquico
{
    public function __construct(
        public NodoId $id,
        public ?NodoId $padre = null,
        public bool $activo = true,
        public ?CadenaJerarquica $cadena = null,
    ) {
        if ($padre === null && $id->nivel !== Nivel::SuperMaster) {
            throw new \InvalidArgumentException('Solo super_master puede ser raíz.');
        }

        if ($padre !== null && $padre->nivel !== $id->nivel->padre()) {
            throw new \InvalidArgumentException('El padre no corresponde al nivel del nodo.');
        }

        if ($cadena === null) {
            return;
        }

        if ($padre === null && ! $cadena->esVacia()) {
            throw new \InvalidArgumentException('Una raíz no tiene cadena de ancestros.');
        }

        if ($padre !== null) {
            if ($cadena->esVacia()) {
                throw new \InvalidArgumentException('Un nodo con padre debe tener cadena de ancestros.');
            }

            $ancestros = $cadena->ancestros();
            $ultimo = $ancestros[array_key_last($ancestros)];

            if (! $ultimo->es($padre)) {
                throw new \InvalidArgumentException('La cadena debe terminar en el padre del nodo.');
            }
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
