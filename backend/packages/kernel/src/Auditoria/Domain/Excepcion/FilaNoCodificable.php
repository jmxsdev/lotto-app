<?php

namespace Lotto\Kernel\Auditoria\Domain\Excepcion;

use RuntimeException;

/**
 * La fila no se pudo codificar como JSON canónico: la cadena se rompe a
 * propósito en lugar de persistir un hash sobre bytes incompletos.
 */
final class FilaNoCodificable extends RuntimeException {}
