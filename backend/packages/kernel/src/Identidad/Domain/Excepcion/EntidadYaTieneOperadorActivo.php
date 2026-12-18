<?php

namespace Lotto\Kernel\Identidad\Domain\Excepcion;

use RuntimeException;

/**
 * Una entidad tiene como máximo un operador activo: activar un segundo
 * operador para la misma entidad es un error de dominio, no un reemplazo
 * del incumbente.
 */
final class EntidadYaTieneOperadorActivo extends RuntimeException
{
    public const MENSAJE = 'La entidad ya tiene un operador activo.';

    /**
     * @param  string  $entidadTipo  Nivel de la entidad (`banca`, `taquilla`, ...).
     * @param  int  $entidadId  Identificador de la entidad dentro de su nivel.
     */
    public function __construct(
        private readonly string $entidadTipo,
        private readonly int $entidadId,
    ) {
        parent::__construct(self::MENSAJE);
    }

    public function entidadTipo(): string
    {
        return $this->entidadTipo;
    }

    public function entidadId(): int
    {
        return $this->entidadId;
    }
}
