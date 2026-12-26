<?php

namespace Lotto\Kernel\Limites\Domain;

/**
 * Resultado de evaluar una venta contra un límite acumulado.
 */
final readonly class ResultadoVenta
{
    private function __construct(
        public bool $permitido,
        public string $motivo,
        public int $restanteCentavos,
    ) {}

    public static function permitido(int $restanteCentavos): self
    {
        return new self(true, '', max(0, $restanteCentavos));
    }

    public static function denegado(string $motivo, int $restanteCentavos = 0): self
    {
        $motivo = trim($motivo);

        if ($motivo === '') {
            throw new \InvalidArgumentException('El motivo de la denegación no puede estar vacío.');
        }

        return new self(false, $motivo, max(0, $restanteCentavos));
    }

    public function esPermitido(): bool
    {
        return $this->permitido;
    }
}
