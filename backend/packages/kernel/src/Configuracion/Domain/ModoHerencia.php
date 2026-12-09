<?php

namespace Lotto\Kernel\Configuracion\Domain;

/**
 * Cómo se valida un override contra el valor efectivo del padre.
 */
enum ModoHerencia: string
{
    case Subset = 'subset';
    case Techo = 'techo';
    case Piso = 'piso';
    case Coalesce = 'coalesce';
}
