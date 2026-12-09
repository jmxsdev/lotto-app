<?php

namespace Lotto\Kernel\Participaciones\Domain;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Período cerrado [desde, hasta] para consultar ventas, premios y participación.
 */
final readonly class Periodo
{
    public function __construct(
        public DateTimeImmutable $desde,
        public DateTimeImmutable $hasta,
    ) {
        if ($hasta < $desde) {
            throw new InvalidArgumentException('El fin del período no puede ser anterior al inicio.');
        }
    }

    public function fin(): DateTimeImmutable
    {
        return $this->hasta;
    }

    public function contiene(DateTimeImmutable $fecha): bool
    {
        return $fecha >= $this->desde && $fecha <= $this->hasta;
    }
}
