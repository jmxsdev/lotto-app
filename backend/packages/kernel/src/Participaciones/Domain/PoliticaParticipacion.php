<?php

namespace Lotto\Kernel\Participaciones\Domain;

use Lotto\Kernel\Jerarquia\Domain\Decision;

/**
 * Reglas puras de suma cero para el árbol de participación.
 *
 * Cada porcentaje de hijo es relativo a la participación del padre: la suma
 * de los hijos directos de un nodo no puede superar el 100% de esa
 * participación. Los porcentajes bajo un nodo sin participación efectiva
 * quedan latentes: se validan igual, pero no reciben monto hasta que un
 * ancestro recupere participación.
 */
final class PoliticaParticipacion
{
    public function retenido(Porcentaje ...$hijos): Porcentaje
    {
        $suma = 0;

        foreach ($hijos as $hijo) {
            $suma += $hijo->bps;
        }

        if ($suma > Porcentaje::TOTAL_BPS) {
            throw new \InvalidArgumentException('La suma de los hijos supera el 100% de la participación del padre.');
        }

        return Porcentaje::desdeBps(Porcentaje::TOTAL_BPS - $suma);
    }

    public function disponible(Porcentaje ...$hijos): Porcentaje
    {
        return $this->retenido(...$hijos);
    }

    public function validarAsignacion(
        Porcentaje $nuevoHijo,
        Porcentaje ...$otrosHijos,
    ): Decision {
        $suma = $nuevoHijo->bps;

        foreach ($otrosHijos as $hijo) {
            $suma += $hijo->bps;
        }

        if ($suma > Porcentaje::TOTAL_BPS) {
            return Decision::denegado('La suma de los hijos supera el 100% de la participación del padre.');
        }

        return Decision::permitido();
    }

    public function validarNodo(NodoParticipacion $nodo): Decision
    {
        $suma = 0;

        foreach ($nodo->hijos as $hijo) {
            $suma += $hijo->asignado->bps;
        }

        if ($suma > Porcentaje::TOTAL_BPS) {
            return Decision::denegado('La suma de los hijos supera el 100% de la participación del padre.');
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
