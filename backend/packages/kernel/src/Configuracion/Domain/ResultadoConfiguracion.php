<?php

namespace Lotto\Kernel\Configuracion\Domain;

/**
 * Resultado de validar un override contra el padre.
 */
final readonly class ResultadoConfiguracion
{
    /**
     * @param  array<string, string>  $errores
     */
    private function __construct(
        public bool $permitido,
        public array $errores,
        public mixed $valorPadre,
    ) {}

    public static function permitido(mixed $valorPadre): self
    {
        return new self(true, [], $valorPadre);
    }

    public static function denegado(string $error, mixed $valorPadre): self
    {
        return new self(false, ['valor' => $error], $valorPadre);
    }

    public function esPermitido(): bool
    {
        return $this->permitido;
    }
}
