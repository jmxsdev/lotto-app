<?php

namespace Lotto\Kernel\Participaciones\Domain;

use Lotto\Kernel\Jerarquia\Domain\EntidadRef;

/**
 * Monto retenido por una entidad tras distribuir la ganancia.
 *
 * `porcentaje` es el porcentaje relativo al padre que originó la asignación
 * de esta entidad (100% para la raíz del sistema), no su parte efectiva
 * sobre el total, que resulta de multiplicar la cadena de ancestros.
 */
final readonly class AsignacionMonto
{
    public function __construct(
        public EntidadRef $entidad,
        public Monto $retenido,
        public Porcentaje $porcentaje,
        public bool $activa = true,
    ) {}
}
