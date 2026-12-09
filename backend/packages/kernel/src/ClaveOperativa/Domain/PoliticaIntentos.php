<?php

namespace Lotto\Kernel\ClaveOperativa\Domain;

use DateTimeImmutable;

/**
 * Política de intentos y bloqueo temporal.
 *
 * Default: 5 intentos fallidos, 15 minutos de bloqueo, por usuario + entidad.
 */
final readonly class PoliticaIntentos
{
    public function __construct(
        public int $maxIntentos = 5,
        public int $minutosBloqueo = 15,
    ) {
        if ($maxIntentos < 1 || $minutosBloqueo < 1) {
            throw new \InvalidArgumentException('La política de intentos no es válida.');
        }
    }

    public function evaluar(EstadoIntentos $estado, DateTimeImmutable $ahora): EstadoIntentos
    {
        if ($estado->bloqueadaHasta !== null && $estado->bloqueadaHasta > $ahora) {
            return $estado;
        }

        if ($estado->bloqueadaHasta !== null) {
            return new EstadoIntentos(0, null);
        }

        return $estado;
    }

    public function registrarFallo(EstadoIntentos $estado, DateTimeImmutable $ahora): EstadoIntentos
    {
        $intentos = $estado->intentos + 1;

        if ($intentos >= $this->maxIntentos) {
            return new EstadoIntentos(
                $intentos,
                $ahora->modify("+{$this->minutosBloqueo} minutes"),
            );
        }

        return new EstadoIntentos($intentos, null);
    }

    public function registrarExito(): EstadoIntentos
    {
        return new EstadoIntentos(0, null);
    }

    public function restantes(EstadoIntentos $estado): int
    {
        return max(0, $this->maxIntentos - $estado->intentos);
    }
}
