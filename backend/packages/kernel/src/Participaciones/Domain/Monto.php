<?php

namespace Lotto\Kernel\Participaciones\Domain;

use InvalidArgumentException;
use Lotto\Kernel\Compartido\Domain\Moneda;

/**
 * Monto en la unidad mínima de la moneda (centavos).
 */
final readonly class Monto
{
    public function __construct(
        public int $centavos,
        public Moneda $moneda,
    ) {
        if ($centavos < 0) {
            throw new InvalidArgumentException('El monto no puede ser negativo.');
        }
    }

    public static function cero(Moneda $moneda): self
    {
        return new self(0, $moneda);
    }

    public function sumar(self $otro): self
    {
        $this->assertMismaMoneda($otro);

        return new self($this->centavos + $otro->centavos, $this->moneda);
    }

    public function restar(self $otro): self
    {
        $this->assertMismaMoneda($otro);

        if ($otro->centavos > $this->centavos) {
            throw new InvalidArgumentException('El monto resultante no puede ser negativo.');
        }

        return new self($this->centavos - $otro->centavos, $this->moneda);
    }

    public function esCero(): bool
    {
        return $this->centavos === 0;
    }

    private function assertMismaMoneda(self $otro): void
    {
        if ($this->moneda !== $otro->moneda) {
            throw new InvalidArgumentException('No se pueden operar montos de monedas distintas.');
        }
    }
}
