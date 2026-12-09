<?php

namespace Lotto\Kernel\ClaveOperativa\Domain;

use InvalidArgumentException;

/**
 * Formato de la clave operativa. Por defecto, PIN numérico de 4 a 8 dígitos.
 */
final readonly class FormatoClave
{
    public function __construct(
        public int $min = 4,
        public int $max = 8,
    ) {
        if ($min < 1 || $max < $min) {
            throw new InvalidArgumentException('Rango de longitud de clave inválido.');
        }
    }

    public static function pin(): self
    {
        return new self(4, 8);
    }

    public function validar(string $clave): bool
    {
        return preg_match('/^\d{'.$this->min.','.$this->max.'}$/', $clave) === 1;
    }

    public function descripcion(): string
    {
        return "PIN numérico de {$this->min} a {$this->max} dígitos.";
    }
}
