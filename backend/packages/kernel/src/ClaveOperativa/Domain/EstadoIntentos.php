<?php

namespace Lotto\Kernel\ClaveOperativa\Domain;

use DateTimeImmutable;

final readonly class EstadoIntentos
{
    public function __construct(
        public int $intentos = 0,
        public ?DateTimeImmutable $bloqueadaHasta = null,
    ) {
        if ($intentos < 0) {
            throw new \InvalidArgumentException('Los intentos no pueden ser negativos.');
        }
    }
}
