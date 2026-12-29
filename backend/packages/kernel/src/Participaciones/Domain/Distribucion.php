<?php

namespace Lotto\Kernel\Participaciones\Domain;

use Lotto\Kernel\Jerarquia\Domain\EntidadRef;

/**
 * Resultado de una consulta de distribución: retenido por entidad.
 */
final readonly class Distribucion
{
    /**
     * @param  AsignacionMonto[]  $asignaciones
     */
    public function __construct(
        public Monto $total,
        public array $asignaciones,
    ) {}

    public function montoDe(EntidadRef $entidad): ?Monto
    {
        foreach ($this->asignaciones as $asignacion) {
            if ($asignacion->entidad->igualA($entidad)) {
                return $asignacion->retenido;
            }
        }

        return null;
    }

    public function sumaRetenida(): Monto
    {
        $total = Monto::cero($this->total->moneda);

        foreach ($this->asignaciones as $asignacion) {
            $total = $total->sumar($asignacion->retenido);
        }

        return $total;
    }
}
