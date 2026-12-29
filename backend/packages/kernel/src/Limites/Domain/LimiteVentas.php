<?php

namespace Lotto\Kernel\Limites\Domain;

use Lotto\Kernel\Compartido\Domain\Moneda;

/**
 * Límite acumulado de ventas para un juego y moneda.
 */
final readonly class LimiteVentas
{
    public function __construct(
        public Moneda $moneda,
        public int $maximoCentavos,
    ) {
        if ($maximoCentavos < 0) {
            throw new \InvalidArgumentException('El máximo no puede ser negativo.');
        }
    }
}
