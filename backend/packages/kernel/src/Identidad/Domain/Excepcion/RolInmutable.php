<?php

namespace Lotto\Kernel\Identidad\Domain\Excepcion;

use RuntimeException;

/**
 * El rol de un usuario es inmutable: una vez asignado, pedir un rol distinto
 * es un error de dominio, no de autorización.
 */
final class RolInmutable extends RuntimeException
{
    public const MENSAJE = 'El rol de un usuario no puede cambiarse una vez asignado.';

    /**
     * @param  array<int, string>  $rolesActuales  Set completo de roles del usuario.
     * @param  string  $rolSolicitado  Rol pedido en la request.
     */
    public function __construct(
        private readonly array $rolesActuales,
        private readonly string $rolSolicitado,
    ) {
        parent::__construct(self::MENSAJE);
    }

    /**
     * @return array<int, string>
     */
    public function rolesActuales(): array
    {
        return $this->rolesActuales;
    }

    public function rolSolicitado(): string
    {
        return $this->rolSolicitado;
    }
}
