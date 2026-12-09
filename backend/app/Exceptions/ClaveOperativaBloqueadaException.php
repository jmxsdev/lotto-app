<?php

namespace App\Exceptions;

use DateTimeImmutable;
use RuntimeException;

class ClaveOperativaBloqueadaException extends RuntimeException
{
    public function __construct(public readonly DateTimeImmutable $bloqueadaHasta)
    {
        parent::__construct('La clave operativa está bloqueada temporalmente.');
    }
}
