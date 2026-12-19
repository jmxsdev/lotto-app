<?php

namespace Lotto\Kernel\Auditoria\Domain;

/**
 * Actor ya resuelto por la capa de aplicación: el sobre no decide quién es.
 */
final readonly class ActorResuelto
{
    /**
     * @param  array<int, string>  $roles
     */
    public function __construct(
        public string $tipo,
        public ?int $id = null,
        public ?string $etiqueta = null,
        public array $roles = [],
    ) {}
}
