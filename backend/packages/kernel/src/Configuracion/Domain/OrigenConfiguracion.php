<?php

namespace Lotto\Kernel\Configuracion\Domain;

/**
 * Origen del valor efectivo de una configuración.
 */
enum OrigenConfiguracion: string
{
    case Propio = 'propio';
    case Heredado = 'heredado';
    case Default = 'default';
}
