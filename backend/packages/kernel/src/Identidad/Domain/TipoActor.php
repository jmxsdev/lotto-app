<?php

namespace Lotto\Kernel\Identidad\Domain;

/**
 * Tipo de actor de autorización: usuario de negocio o principal de sistema.
 *
 * El `system_admin` es el único actor de sistema; no pertenece al árbol ni
 * tiene rol de negocio.
 */
enum TipoActor: string
{
    case Negocio = 'negocio';
    case Sistema = 'sistema';
}
