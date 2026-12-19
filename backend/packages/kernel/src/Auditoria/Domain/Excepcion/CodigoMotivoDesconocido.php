<?php

namespace Lotto\Kernel\Auditoria\Domain\Excepcion;

use InvalidArgumentException;

/**
 * Código de motivo fuera del conjunto cerrado.
 */
final class CodigoMotivoDesconocido extends InvalidArgumentException {}
