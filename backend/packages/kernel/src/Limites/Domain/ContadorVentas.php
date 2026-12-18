<?php

namespace Lotto\Kernel\Limites\Domain;

/**
 * Acumulado de ventas de una entidad/juego/moneda.
 *
 * Es un valor inmutable: el adaptador atómico crea una instancia nueva al
 * registrar una venta.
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

    public function registrar(int $montoCentavos): self
    {
        if ($montoCentavos <= 0) {
            throw new \InvalidArgumentException('El monto debe ser positivo.');
        }

        return new self($this->moneda, $this->acumuladoCentavos + $montoCentavos);
    }
}
