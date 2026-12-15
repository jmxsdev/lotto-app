<?php

namespace Lotto\Kernel\Entidades\Domain;

/**
 * Ficha de contacto de una entidad.
 *
 * No se hereda: cada entidad tiene la suya (D-11).
 */
final readonly class FichaContacto
{
    public function __construct(
        public ?string $email = null,
        public ?string $telefono = null,
        public ?string $direccion = null,
        public ?string $estado = null,
        public ?string $municipio = null,
    ) {}

    /**
     * @param  array<string, mixed>  $datos
     */
    public static function desde(array $datos): self
    {
        return new self(
            email: self::texto($datos['email'] ?? null),
            telefono: self::texto($datos['telefono'] ?? null),
            direccion: self::texto($datos['direccion'] ?? null),
            estado: self::texto($datos['estado'] ?? null),
            municipio: self::texto($datos['municipio'] ?? null),
        );
    }

    /**
     * @return array<string, string|null>
     */
    public function aArray(): array
    {
        return [
            'email' => $this->email,
            'telefono' => $this->telefono,
            'direccion' => $this->direccion,
            'estado' => $this->estado,
            'municipio' => $this->municipio,
        ];
    }

    private static function texto(mixed $valor): ?string
    {
        if ($valor === null) {
            return null;
        }

        // Solo espacios en blanco visibles: los caracteres de control quedan
        // para que `ValidadorFicha` los rechace con 422.
        $texto = trim((string) $valor, " \t\n\r");

        return $texto === '' ? null : $texto;
    }
}
