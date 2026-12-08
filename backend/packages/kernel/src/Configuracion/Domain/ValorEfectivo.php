<?php

namespace Lotto\Kernel\Configuracion\Domain;

/**
 * Valor efectivo de un parámetro en un nodo.
 */
final readonly class ValorEfectivo
{
    public function __construct(
        public mixed $valor,
        public OrigenConfiguracion $origen,
        public mixed $limitePadre = null,
    ) {}
}
