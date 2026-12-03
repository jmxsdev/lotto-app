<?php

namespace Lotto\Kernel\Jerarquia\Domain;

/**
 * Recurso sobre el que se evalúa la visibilidad del alcance.
 */
final readonly class Recurso
{
    public function __construct(public NodoJerarquico $nodo) {}
}
