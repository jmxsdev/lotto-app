<?php

namespace Lotto\Kernel\Participaciones\Domain;

use Lotto\Kernel\Jerarquia\Domain\Decision;

/**
 * Reglas puras de suma cero para el árbol de participación.
 */
final class PoliticaParticipacion
{
    public function retenido(Porcentaje $asignado, Porcentaje ...$hijos): Porcentaje
    {
        $suma = 0;

        foreach ($hijos as $hijo) {
            $suma += $hijo->bps;
        }

        if ($suma > $asignado->bps) {
            throw new \InvalidArgumentException('La suma de los hijos supera el porcentaje asignado.');
        }

        return Porcentaje::desdeBps($asignado->bps - $suma);
    }

    public function disponible(Porcentaje $asignado, Porcentaje ...$hijos): Porcentaje
    {
        return $this->retenido($asignado, ...$hijos);
    }

    public function validarAsignacion(
        Porcentaje $asignado,
        Porcentaje $nuevoHijo,
        Porcentaje ...$otrosHijos,
    ): Decision {
        $suma = $nuevoHijo->bps;

        foreach ($otrosHijos as $hijo) {
            $suma += $hijo->bps;
        }

        if ($suma > $asignado->bps) {
            return Decision::denegado('La suma de los hijos supera el porcentaje asignado al padre.');
        }

        return Decision::permitido();
    }

    public function validarNodo(NodoParticipacion $nodo): Decision
    {
        $suma = 0;

        foreach ($nodo->hijos as $hijo) {
            $suma += $hijo->asignado->bps;

            if ($hijo->asignado->esMayorQue($nodo->asignado)) {
                return Decision::denegado('Un hijo no puede superar el porcentaje del padre.');
            }
        }

        if ($suma > $nodo->asignado->bps) {
            return Decision::denegado('La suma de los hijos supera el porcentaje del padre.');
        }

        foreach ($nodo->hijos as $hijo) {
            $decision = $this->validarNodo($hijo);

            if ($decision->esDenegado()) {
                return $decision;
            }
        }

        return Decision::permitido();
    }
}
