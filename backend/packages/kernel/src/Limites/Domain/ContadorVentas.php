<?php

namespace Lotto\Kernel\Limites\Domain;

use Lotto\Kernel\Compartido\Domain\Moneda;

/**
 * Acumulado de ventas de una entidad/juego/moneda.
 *
 * Es un valor inmutable de lectura para evaluar el margen disponible contra
 * un límite; el adaptador atómico persiste el acumulado.
 */
final readonly class ContadorVentas
{
    public function __construct(
        public Moneda $moneda,
        public int $acumuladoCentavos = 0,
    ) {
        if ($acumuladoCentavos < 0) {
            throw new \InvalidArgumentException('El acumulado no puede ser negativo.');
        }
    }

    public function restante(LimiteVentas $limite): int
    {
        if ($limite->moneda !== $this->moneda) {
            return 0;
        }

        return max(0, $limite->maximoCentavos - $this->acumuladoCentavos);
    }
}
