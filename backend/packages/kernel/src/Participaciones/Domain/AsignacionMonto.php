<?php

namespace Lotto\Kernel\Participaciones\Domain;

/**
 * Monto retenido por una entidad tras distribuir la ganancia.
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
