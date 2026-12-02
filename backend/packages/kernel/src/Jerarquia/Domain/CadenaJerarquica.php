<?php

namespace Lotto\Kernel\Jerarquia\Domain;

/**
 * Camino ordenado de ancestros de un nodo, desde la raíz hasta el padre.
 */
final readonly class CadenaJerarquica
{
    /**
     * @param  NodoId[]  $ancestros
     */
    public function __construct(private array $ancestros)
    {
        foreach ($ancestros as $ancestro) {
            if (! $ancestro instanceof NodoId) {
                throw new \InvalidArgumentException('La cadena jerárquica solo acepta NodoId.');
            }
        }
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
