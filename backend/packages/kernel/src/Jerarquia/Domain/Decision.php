<?php

namespace Lotto\Kernel\Jerarquia\Domain;

/**
 * Resultado de una decisión de autorización.
 */
final readonly class Decision
{
    private function __construct(
        private bool $permitido,
        private ?string $motivo = null,
    ) {}

    public static function permitido(): self
    {
        return new self(true);
    }

    public static function denegado(string $motivo): self
    {
        $motivo = trim($motivo);

        if ($motivo === '') {
            throw new \InvalidArgumentException('El motivo de la denegación no puede estar vacío.');
        }

        return new self(false, $motivo);
    }

    public function esPermitido(): bool
    {
        return $this->permitido;
    }

    public function esDenegado(): bool
    {
        return ! $this->permitido;
    }

    public function motivo(): ?string
    {
        return $this->motivo;
    }
}
