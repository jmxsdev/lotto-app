<?php

namespace Lotto\Kernel\Participaciones\Domain;

use Lotto\Kernel\Jerarquia\Domain\EntidadRef;

/**
 * Nodo del árbol de participación en un momento dado.
 *
 * `asignado` es el porcentaje que el padre asigna a este nodo sobre la
 * participación del propio padre (el root tiene 100%). Los hijos son
 * directos; cada hijo conserva el resto de su propia participación como
 * retenido. Un nodo sin participación efectiva puede conservar porcentajes
 * de hijos latentes: no reciben monto hasta que un ancestro recupere
 * participación.
 */
final readonly class NodoParticipacion
{
    /**
     * @param  NodoParticipacion[]  $hijos
     */
    public function __construct(
        public EntidadRef $entidad,
        public Porcentaje $asignado,
        public array $hijos = [],
        public bool $activa = true,
    ) {}

    public function retenido(PoliticaParticipacion $politica): Porcentaje
    {
        return $politica->retenido(...array_map(
            static fn (self $hijo): Porcentaje => $hijo->asignado,
            $this->hijos,
        ));
    }
}
