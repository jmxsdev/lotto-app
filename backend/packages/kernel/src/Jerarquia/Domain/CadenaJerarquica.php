<?php

namespace Lotto\Kernel\Jerarquia\Domain;

use Lotto\Kernel\Identidad\Domain\Nivel;

/**
 * Camino ordenado de ancestros de un nodo, desde `super_master` hasta el padre
 * inmediato. Cada elemento debe ser el padre del siguiente según `Nivel`.
 */
final readonly class CadenaJerarquica
{
    /**
     * @var NodoId[]
     */
    private array $ancestros;

    /**
     * @param  NodoId[]  $ancestros
     */
    public function __construct(array $ancestros)
    {
        $normalizados = array_values($ancestros);

        foreach ($normalizados as $ancestro) {
            if (! $ancestro instanceof NodoId) {
                throw new \InvalidArgumentException('La cadena jerárquica solo acepta NodoId.');
            }
        }

        if ($normalizados !== [] && $normalizados[0]->nivel !== Nivel::SuperMaster) {
            throw new \InvalidArgumentException('La cadena jerárquica debe empezar en super_master.');
        }

        for ($i = 1; $i < count($normalizados); $i++) {
            if ($normalizados[$i - 1]->nivel !== $normalizados[$i]->nivel->padre()) {
                throw new \InvalidArgumentException('La cadena jerárquica no respeta el orden raíz → padre.');
            }
        }

        $this->ancestros = $normalizados;
    }

    /**
     * @return NodoId[]
     */
    public function ancestros(): array
    {
        return $this->ancestros;
    }

    public function contiene(NodoId $nodo): bool
    {
        foreach ($this->ancestros as $ancestro) {
            if ($ancestro->es($nodo)) {
                return true;
            }
        }

        return false;
    }

    public function profundidad(): int
    {
        return count($this->ancestros);
    }

    public function esVacia(): bool
    {
        return $this->ancestros === [];
    }
}
