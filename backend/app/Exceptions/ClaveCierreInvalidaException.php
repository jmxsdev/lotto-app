<?php

namespace App\Exceptions;

use DateTimeImmutable;
use RuntimeException;

/**
 * Fallo de validación de la clave de cierre en el flujo de cierre.
 *
 * Lleva el motivo y, cuando se conoce, la entidad dueña de la clave usada,
 * para que el cierre pueda auditar el intento aunque la transacción revierta.
 */
class ClaveCierreInvalidaException extends RuntimeException
{
    public const SIN_CLAVE = 'sin_clave';

    public const CLAVE_INCORRECTA = 'clave_incorrecta';

    public const LOCKOUT = 'lockout';

    public function __construct(
        public readonly string $motivo,
        public readonly ?string $claveEntidadTipo,
        public readonly ?int $claveEntidadId,
        public readonly ?DateTimeImmutable $bloqueadaHasta,
        string $message,
    ) {
        parent::__construct($message);
    }
}
