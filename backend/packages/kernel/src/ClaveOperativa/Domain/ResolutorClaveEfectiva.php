<?php

namespace Lotto\Kernel\ClaveOperativa\Domain;

use Lotto\Kernel\Participaciones\Domain\EntidadRef;

/**
 * Resuelve la clave operativa efectiva de una cadena de ancestros.
 *
 * La cadena llega ordenada del ancestro más cercano al más lejano. Gana la
 * primera entidad con una clave activa del tipo solicitado.
 */
final class ResolutorClaveEfectiva
{
    /**
     * @param  list<EntidadRef>  $cadena
     * @param  array<string, bool>  $conClave  mapa "tipo:id" => true
     */
    public function resolver(array $cadena, array $conClave): ?EntidadRef
    {
        foreach ($cadena as $entidad) {
            if (($conClave[$entidad->clave()] ?? false) === true) {
                return $entidad;
            }
        }

        return null;
    }
}
