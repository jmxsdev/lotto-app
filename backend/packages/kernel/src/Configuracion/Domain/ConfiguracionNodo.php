<?php

namespace Lotto\Kernel\Configuracion\Domain;

use Lotto\Kernel\Identidad\Domain\Nivel;

/**
 * Configuración propia de un nodo de la cadena.
 *
 * No guarda `parent_id`: la cadena se recibe ordenada desde la raíz hasta la
 * entidad y se resuelve por el árbol actual.
 */
final readonly class ConfiguracionNodo
{
    /**
     * @param  array<string, mixed>  $valores
     */
    public function __construct(
        public Nivel $nivel,
        public array $valores = [],
    ) {}

    public function valor(ParametroConfiguracion $parametro): mixed
    {
        return $this->valores[$parametro->value] ?? null;
    }

    public function tiene(ParametroConfiguracion $parametro): bool
    {
        return array_key_exists($parametro->value, $this->valores);
    }
}
