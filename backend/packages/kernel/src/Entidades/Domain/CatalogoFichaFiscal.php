<?php

namespace Lotto\Kernel\Entidades\Domain;

/**
 * Catálogo por defecto de valores fiscales permitidos en Venezuela.
 *
 * Los catálogos son inyectables en `ValidadorFicha` para que otro sistema
 * pueda cambiarlos sin modificar el kernel.
 */
final class CatalogoFichaFiscal
{
    /**
     * @var list<string>
     */
    public const PAISES = ['VE'];

    /**
     * @var list<string>
     */
    public const REGIMENES_FISCALES = ['ordinario', 'formal', 'especial'];

    /**
     * @return list<string>
     */
    public static function paises(): array
    {
        return self::PAISES;
    }

    /**
     * @return list<string>
     */
    public static function regimenesFiscales(): array
    {
        return self::REGIMENES_FISCALES;
    }
}
