<?php

namespace Lotto\Kernel\Participaciones\Domain;

use InvalidArgumentException;

/**
 * Porcentaje de participación en basis points (1% = 100 bps; 100% = 10_000).
 *
 * Es un valor inmutable y nunca usa floats internamente.
 */
final readonly class Porcentaje
{
    public const TOTAL_BPS = 10_000;

    private function __construct(public int $bps)
    {
        if ($bps < 0 || $bps > self::TOTAL_BPS) {
            throw new InvalidArgumentException('El porcentaje debe estar entre 0 y 10.000 bps.');
        }
    }

    public static function desdeBps(int $bps): self
    {
        return new self($bps);
    }

    public static function desdePorcentaje(float|int|string $porcentaje): self
    {
        $valor = (float) $porcentaje;

        if ($valor < 0 || $valor > 100) {
            throw new InvalidArgumentException('El porcentaje debe estar entre 0 y 100.');
        }

        return new self((int) round($valor * 100));
    }

    public static function cero(): self
    {
        return new self(0);
    }

    public static function cien(): self
    {
        return new self(self::TOTAL_BPS);
    }

    public function sumar(self $otro): self
    {
        return new self($this->bps + $otro->bps);
    }

    public function restar(self $otro): self
    {
        if ($otro->bps > $this->bps) {
            throw new InvalidArgumentException('El porcentaje resultante no puede ser negativo.');
        }

        return new self($this->bps - $otro->bps);
    }

    public function esCero(): bool
    {
        return $this->bps === 0;
    }

    public function esMayorQue(self $otro): bool
    {
        return $this->bps > $otro->bps;
    }

    public function igualA(self $otro): bool
    {
        return $this->bps === $otro->bps;
    }

    public function aPorcentaje(): string
    {
        return number_format($this->bps / 100, 2, '.', '');
    }

    public function aplicarA(int $centavos): int
    {
        if ($centavos < 0) {
            throw new InvalidArgumentException('El monto no puede ser negativo.');
        }

        return intdiv($centavos * $this->bps, self::TOTAL_BPS);
    }
}
