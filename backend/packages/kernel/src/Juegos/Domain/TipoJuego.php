<?php

namespace Lotto\Kernel\Juegos\Domain;

use InvalidArgumentException;

/**
 * Tipo de juego definido por el sistema (lotería, deportivas, etc.).
 */
final readonly class TipoJuego
{
    public function __construct(
        public string $codigo,
        public string $nombre,
        public EsquemaLimites $esquema,
        public bool $activo = true,
    ) {
        if (trim($codigo) === '' || trim($nombre) === '') {
            throw new InvalidArgumentException('El tipo de juego debe tener código y nombre.');
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function desdeArray(array $data): self
    {
        $esquema = $data['limites_schema'] ?? [];

        if (is_string($esquema)) {
            $esquema = json_decode($esquema, true, 512, JSON_THROW_ON_ERROR);
        }

        return new self(
            (string) ($data['codigo'] ?? ''),
            (string) ($data['nombre'] ?? ''),
            EsquemaLimites::desdeArray(is_array($esquema) ? $esquema : []),
            (bool) ($data['activo'] ?? true),
        );
    }
}
