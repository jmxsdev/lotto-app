<?php

namespace Lotto\Kernel\Participaciones\Domain;

/**
 * Nodo del árbol de participación en un momento dado.
 *
 * `asignado` es el porcentaje que el nodo recibió de su padre (el root tiene
 * 100%). Los hijos son directos; el nodo conserva el resto como retenido.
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
        return $politica->retenido($this->asignado, ...array_map(
            static fn (self $hijo): Porcentaje => $hijo->asignado,
            $this->hijos,
        ));
    }
}
