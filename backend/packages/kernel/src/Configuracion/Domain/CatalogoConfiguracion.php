<?php

namespace Lotto\Kernel\Configuracion\Domain;

/**
 * Catálogo de modos y defaults por parámetro.
 */
final class CatalogoConfiguracion
{
    public static function modo(ParametroConfiguracion $parametro): ModoHerencia
    {
        return match ($parametro) {
            ParametroConfiguracion::MonedasPermitidas => ModoHerencia::Subset,
            ParametroConfiguracion::VigenciaPremios,
            ParametroConfiguracion::TiempoEliminacion => ModoHerencia::Techo,
        };
    }

    public static function default(ParametroConfiguracion $parametro): mixed
    {
        return match ($parametro) {
            ParametroConfiguracion::MonedasPermitidas => ['bs' => true, 'usd' => true],
            default => null,
        };
    }
}
