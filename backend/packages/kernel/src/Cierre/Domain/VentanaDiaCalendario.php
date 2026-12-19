<?php

namespace Lotto\Kernel\Cierre\Domain;

use DateTimeImmutable;
use DateTimeInterface;

/**
 * Ventana del día calendario de un instante: [inicio del día, +1 día).
 *
 * Los límites usan la zona del instante recibido, no una constante: el día
 * calendario de una taquilla es el de su zona operativa.
 */
final readonly class VentanaDiaCalendario
{
    private function __construct(
        public DateTimeImmutable $inicio,
        public DateTimeImmutable $fin,
    ) {}

    public static function delInstante(DateTimeInterface $instante): self
    {
        $inicio = DateTimeImmutable::createFromInterface($instante)->setTime(0, 0, 0);

        return new self($inicio, $inicio->modify('+1 day'));
    }

    public function contiene(DateTimeInterface $instante): bool
    {
        return $instante >= $this->inicio && $instante < $this->fin;
    }
}
