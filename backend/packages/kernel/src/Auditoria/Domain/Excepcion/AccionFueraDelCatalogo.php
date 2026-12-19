<?php

namespace Lotto\Kernel\Auditoria\Domain\Excepcion;

use RuntimeException;

/**
 * La acción declarada no pertenece al catálogo (base + propias de la app).
 */
final class AccionFueraDelCatalogo extends RuntimeException {}
