<?php

namespace Lotto\Kernel\Auditoria\Domain\Excepcion;

use RuntimeException;

/**
 * Evento rechazado por las reglas del sobre: el campo y el mensaje viajan con
 * la excepción para que la aplicación los traduzca en su frontera sin
 * inventar vocabulario.
 */
final class EventoInvalido extends RuntimeException
{
    public function __construct(
        private readonly string $campo,
        private readonly string $mensaje,
    ) {
        parent::__construct($mensaje);
    }

    public function campo(): string
    {
        return $this->campo;
    }

    public function mensaje(): string
    {
        return $this->mensaje;
    }
}
