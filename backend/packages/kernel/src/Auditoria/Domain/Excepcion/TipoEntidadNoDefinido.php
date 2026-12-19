<?php

namespace Lotto\Kernel\Auditoria\Domain\Excepcion;

use RuntimeException;

/**
 * La acción no declara tipo de entidad por defecto: el llamante debe enviarlo.
 */
final class TipoEntidadNoDefinido extends RuntimeException {}
