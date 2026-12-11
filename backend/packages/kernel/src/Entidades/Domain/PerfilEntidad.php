<?php

namespace Lotto\Kernel\Entidades\Domain;

/**
 * Perfil de una entidad: identidad, contacto y fiscal.
 *
 * No incluye configuración heredada (D-04) ni participación (D-13).
 */
final readonly class PerfilEntidad
{
    public function __construct(
        public string $nombre,
        public string $codigo,
        public FichaContacto $contacto,
        public FichaFiscal $fiscal,
    ) {}

    /**
     * @param  array<string, mixed>  $datos
     */
    public static function desde(array $datos): self
    {
        return new self(
            nombre: trim((string) ($datos['nombre'] ?? '')),
            codigo: trim((string) ($datos['codigo'] ?? '')),
            contacto: FichaContacto::desde($datos['contacto'] ?? $datos),
            fiscal: FichaFiscal::desde($datos['fiscal'] ?? $datos),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function aArray(): array
    {
        return [
            'nombre' => $this->nombre,
            'codigo' => $this->codigo,
            'contacto' => $this->contacto->aArray(),
            'fiscal' => $this->fiscal->aArray(),
        ];
    }
}
