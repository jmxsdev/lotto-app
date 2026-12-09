<?php

namespace Lotto\Kernel\Juegos\Domain;

use InvalidArgumentException;

/**
 * Campo configurable de un tipo de juego.
 *
 * `source = participaciones` indica que el valor no vive en el límite: lo
 * resuelve/valida el módulo de participaciones.
 */
final readonly class CampoLimite
{
    public function __construct(
        public string $key,
        public string $label,
        public string $tipo = 'decimal',
        public bool $requerido = false,
        public ?float $min = null,
        public ?float $max = null,
        public ?string $source = null,
    ) {
        if (trim($key) === '' || trim($label) === '') {
            throw new InvalidArgumentException('El campo debe tener key y label.');
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function desdeArray(array $data): self
    {
        return new self(
            (string) ($data['key'] ?? ''),
            (string) ($data['label'] ?? ''),
            (string) ($data['type'] ?? 'decimal'),
            (bool) ($data['required'] ?? false),
            isset($data['min']) ? (float) $data['min'] : null,
            isset($data['max']) ? (float) $data['max'] : null,
            isset($data['source']) ? (string) $data['source'] : null,
        );
    }

    public function esParticipacion(): bool
    {
        return $this->source === 'participaciones';
    }
}
