<?php

namespace Lotto\Kernel\Juegos\Domain;

/**
 * Columnas/validaciones de límites de un tipo de juego.
 */
final readonly class EsquemaLimites
{
    /**
     * @param  CampoLimite[]  $campos
     */
    public function __construct(public array $campos)
    {
        foreach ($campos as $campo) {
            if (! $campo instanceof CampoLimite) {
                throw new \InvalidArgumentException('El esquema solo admite CampoLimite.');
            }
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $campos
     */
    public static function desdeArray(array $campos): self
    {
        return new self(array_map(
            static fn (array $campo): CampoLimite => CampoLimite::desdeArray($campo),
            $campos,
        ));
    }

    public function campo(string $key): ?CampoLimite
    {
        foreach ($this->campos as $campo) {
            if ($campo->key === $key) {
                return $campo;
            }
        }

        return null;
    }

    /**
     * @return string[]
     */
    public function claves(): array
    {
        return array_map(static fn (CampoLimite $campo): string => $campo->key, $this->campos);
    }
}
