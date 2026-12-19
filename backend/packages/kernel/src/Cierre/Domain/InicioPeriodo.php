<?php

namespace Lotto\Kernel\Cierre\Domain;

use DateTimeInterface;

/**
 * Inicio del período de un cierre.
 *
 * El período es continuo por taquilla: arranca donde terminó el cierre
 * anterior; si no hay cierre previo, en la primera apuesta anterior al fin;
 * si nunca hubo actividad, en el propio fin.
 */
final class InicioPeriodo
{
    public static function resolver(
        ?DateTimeInterface $finUltimoCierre,
        ?DateTimeInterface $primeraApuesta,
        DateTimeInterface $fechaFin,
    ): DateTimeInterface {
        return $finUltimoCierre ?? $primeraApuesta ?? $fechaFin;
    }
}
