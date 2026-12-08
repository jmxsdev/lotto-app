<?php

namespace Lotto\Kernel\Configuracion\Domain;

/**
 * Resultado de ajustar un override por una cascada del padre.
 */
final readonly class AjusteConfiguracion
{
    public function __construct(
        public mixed $valor,
        public bool $ajustado,
        public ?string $motivo = null,
    ) {}
}
