<?php

namespace Lotto\Kernel\Configuracion\Domain;

/**
 * Resuelve el valor efectivo de un parámetro a lo largo de una cadena de
 * configuración ordenada desde la raíz hasta la entidad.
 */
final class ResolutorConfiguracion
{
    /**
     * @param  ConfiguracionNodo[]  $cadena
     */
    public function resolver(array $cadena, ParametroConfiguracion $parametro): ValorEfectivo
    {
        $cadena = array_values($cadena);
        $indice = $this->ultimoIndiceConValor($cadena, $parametro);

        if ($indice === null) {
            return new ValorEfectivo(
                CatalogoConfiguracion::default($parametro),
                OrigenConfiguracion::Default,
            );
        }

        $padre = $this->resolver(array_slice($cadena, 0, $indice), $parametro);

        return new ValorEfectivo(
            $cadena[$indice]->valor($parametro),
            $indice === count($cadena) - 1
                ? OrigenConfiguracion::Propio
                : OrigenConfiguracion::Heredado,
            $padre->valor,
        );
    }

    /**
     * Valida un override del último nodo contra el valor efectivo del padre.
     *
     * @param  ConfiguracionNodo[]  $cadena
     */
    public function validarOverride(
        array $cadena,
        ParametroConfiguracion $parametro,
        mixed $valor,
    ): ResultadoConfiguracion {
        $cadena = array_values($cadena);
        $padre = $this->resolver(
            array_slice($cadena, 0, max(0, count($cadena) - 1)),
            $parametro,
        )->valor;

        if ($valor === null) {
            return ResultadoConfiguracion::permitido($padre);
        }

        return match (CatalogoConfiguracion::modo($parametro)) {
            ModoHerencia::Coalesce => ResultadoConfiguracion::permitido($padre),
            ModoHerencia::Subset => $this->validarSubset($valor, $padre),
            ModoHerencia::Techo => $this->validarTecho($valor, $padre),
            ModoHerencia::Piso => $this->validarPiso($valor, $padre),
        };
    }

    /**
     * @param  ConfiguracionNodo[]  $cadena
     */
    private function ultimoIndiceConValor(array $cadena, ParametroConfiguracion $parametro): ?int
    {
        $indice = null;

        foreach ($cadena as $posicion => $nodo) {
            if ($nodo->tiene($parametro)) {
                $indice = $posicion;
            }
        }

        return $indice;
    }

    private function validarSubset(mixed $valor, mixed $padre): ResultadoConfiguracion
    {
        if (! is_array($valor) || ! is_array($padre)) {
            return ResultadoConfiguracion::denegado('El valor debe ser un conjunto de monedas.', $padre);
        }

        foreach ($valor as $clave => $permitida) {
            if ($permitida === true && ($padre[$clave] ?? false) !== true) {
                return ResultadoConfiguracion::denegado(
                    "La moneda {$clave} no está permitida por el nivel superior.",
                    $padre,
                );
            }
        }

        return ResultadoConfiguracion::permitido($padre);
    }

    private function validarTecho(mixed $valor, mixed $padre): ResultadoConfiguracion
    {
        if (! is_numeric($valor)) {
            return ResultadoConfiguracion::denegado('El valor debe ser numérico.', $padre);
        }

        if ($padre !== null && is_numeric($padre) && (float) $valor > (float) $padre) {
            return ResultadoConfiguracion::denegado(
                "El valor {$valor} no puede superar el límite del nivel superior ({$padre}).",
                $padre,
            );
        }

        return ResultadoConfiguracion::permitido($padre);
    }

    private function validarPiso(mixed $valor, mixed $padre): ResultadoConfiguracion
    {
        if (! is_numeric($valor)) {
            return ResultadoConfiguracion::denegado('El valor debe ser numérico.', $padre);
        }

        if ($padre !== null && is_numeric($padre) && (float) $valor < (float) $padre) {
            return ResultadoConfiguracion::denegado(
                "El valor {$valor} no puede ser menor que el límite del nivel superior ({$padre}).",
                $padre,
            );
        }

        return ResultadoConfiguracion::permitido($padre);
    }
}
