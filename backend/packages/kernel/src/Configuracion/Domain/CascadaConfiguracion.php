<?php

namespace Lotto\Kernel\Configuracion\Domain;

/**
 * Ajusta overrides de hijos cuando cambia el valor efectivo del padre
 * (política B de D-04): techo/piso se recortan, subset se intersecta.
 */
final class CascadaConfiguracion
{
    /**
     * @param  array<int, mixed>  $hijos
     * @return array<int, AjusteConfiguracion>
     */
    public function ajustar(
        ParametroConfiguracion $parametro,
        mixed $nuevoPadre,
        array $hijos,
    ): array {
        $ajustes = [];

        foreach ($hijos as $valor) {
            $ajustes[] = $this->ajustarUno($parametro, $nuevoPadre, $valor);
        }

        return $ajustes;
    }

    private function ajustarUno(
        ParametroConfiguracion $parametro,
        mixed $nuevoPadre,
        mixed $valor,
    ): AjusteConfiguracion {
        if ($valor === null || $nuevoPadre === null) {
            return new AjusteConfiguracion($valor, false);
        }

        return match (CatalogoConfiguracion::modo($parametro)) {
            ModoHerencia::Coalesce => new AjusteConfiguracion($valor, false),
            ModoHerencia::Subset => $this->ajustarSubset($valor, $nuevoPadre),
            ModoHerencia::Techo => $this->ajustarTecho($valor, $nuevoPadre),
            ModoHerencia::Piso => $this->ajustarPiso($valor, $nuevoPadre),
        };
    }

    private function ajustarSubset(mixed $valor, mixed $padre): AjusteConfiguracion
    {
        if (! is_array($valor) || ! is_array($padre)) {
            return new AjusteConfiguracion($valor, false);
        }

        $ajustado = false;

        foreach ($valor as $clave => $permitida) {
            if ($permitida === true && ($padre[$clave] ?? false) !== true) {
                $valor[$clave] = false;
                $ajustado = true;
            }
        }

        return new AjusteConfiguracion($valor, $ajustado, $ajustado ? 'Subconjunto recortado.' : null);
    }

    private function ajustarTecho(mixed $valor, mixed $padre): AjusteConfiguracion
    {
        if (! is_numeric($valor) || ! is_numeric($padre) || (float) $valor <= (float) $padre) {
            return new AjusteConfiguracion($valor, false);
        }

        return new AjusteConfiguracion($padre, true, 'Valor recortado al techo del padre.');
    }

    private function ajustarPiso(mixed $valor, mixed $padre): AjusteConfiguracion
    {
        if (! is_numeric($valor) || ! is_numeric($padre) || (float) $valor >= (float) $padre) {
            return new AjusteConfiguracion($valor, false);
        }

        return new AjusteConfiguracion($padre, true, 'Valor elevado al piso del padre.');
    }
}
