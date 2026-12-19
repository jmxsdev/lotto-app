<?php

namespace Lotto\Kernel\Cierre\Domain;

use DateTimeImmutable;
use DateTimeInterface;

/**
 * Días calendario que una taquilla tiene pendientes de cierre automático.
 *
 * Se enumeran en orden ascendente desde el día siguiente al último cierre
 * automático hasta ayer. Sin cierre automático previo solo queda ayer: no se
 * rellena historia anterior a la funcionalidad. Nunca se enumera un día
 * anterior a la creación de la taquilla ni el día en curso.
 */
final class DiasPendientesDeCierre
{
    /**
     * @return list<DateTimeImmutable> días a las 00:00 de la zona de `$hoy`
     */
    public static function enumerar(
        ?DateTimeInterface $ultimoDiaCierre,
        DateTimeInterface $creacionTaquilla,
        DateTimeInterface $hoy,
    ): array {
        $zona = $hoy->getTimezone();

        $ayer = self::medianoche($hoy, $zona)->modify('-1 day');
        $creacion = self::medianoche($creacionTaquilla, $zona);

        $inicio = $ultimoDiaCierre === null
            ? $ayer
            : self::medianoche($ultimoDiaCierre, $zona)->modify('+1 day');

        if ($inicio < $creacion) {
            $inicio = $creacion;
        }

        if ($inicio > $ayer) {
            return [];
        }

        $dias = [];
        $dia = $inicio;

        while ($dia <= $ayer) {
            $dias[] = $dia;
            $dia = $dia->modify('+1 day');
        }

        return $dias;
    }

    private static function medianoche(DateTimeInterface $instante, \DateTimeZone $zona): DateTimeImmutable
    {
        return DateTimeImmutable::createFromInterface($instante)->setTimezone($zona)->setTime(0, 0, 0);
    }
}
