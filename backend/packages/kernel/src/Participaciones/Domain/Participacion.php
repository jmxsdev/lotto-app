<?php

namespace Lotto\Kernel\Participaciones\Domain;

use DateTimeImmutable;
use Lotto\Kernel\Jerarquia\Domain\EntidadRef;

/**
 * Asignación histórica de un padre a un hijo.
 *
 * `juegoId = null` es la participación global (total del sistema); un id es la
 * participación de ese juego. La fila por juego reemplaza a la global.
 * El porcentaje es relativo a la participación del padre.
 */
final readonly class Participacion
{
    public function __construct(
        public EntidadRef $padre,
        public EntidadRef $hijo,
        public ?int $juegoId,
        public Porcentaje $porcentaje,
        public DateTimeImmutable $vigenteDesde,
        public ?DateTimeImmutable $vigenteHasta = null,
    ) {
        if ($juegoId !== null && $juegoId <= 0) {
            throw new \InvalidArgumentException('El juego debe ser un id positivo o null.');
        }

        if ($vigenteHasta !== null && $vigenteHasta < $vigenteDesde) {
            throw new \InvalidArgumentException('La vigencia no puede terminar antes de empezar.');
        }
    }

    public function esGlobal(): bool
    {
        return $this->juegoId === null;
    }

    public function vigenteEn(DateTimeImmutable $fecha): bool
    {
        return $fecha >= $this->vigenteDesde
            && ($this->vigenteHasta === null || $fecha < $this->vigenteHasta);
    }
}
