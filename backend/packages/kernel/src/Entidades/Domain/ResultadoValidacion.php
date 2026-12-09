<?php

namespace Lotto\Kernel\Entidades\Domain;

/**
 * Resultado de validación de una ficha.
 *
 * No lanza excepciones: el adaptador HTTP decide cómo mapear los errores.
 */
final readonly class ResultadoValidacion
{
    /**
     * @param  array<string, string>  $errores
     */
    private function __construct(private array $errores) {}

    public static function valido(): self
    {
        return new self([]);
    }

    /**
     * @param  array<string, string>  $errores
     */
    public static function invalido(array $errores): self
    {
        return new self($errores);
    }

    public function esValido(): bool
    {
        return $this->errores === [];
    }

    /**
     * @return array<string, string>
     */
    public function errores(): array
    {
        return $this->errores;
    }
}
