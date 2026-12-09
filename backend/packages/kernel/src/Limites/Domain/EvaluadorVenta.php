<?php

namespace Lotto\Kernel\Limites\Domain;

/**
 * Evalúa si una venta cabe en el límite acumulado.
 *
 * El contador es por entidad + juego + moneda (opción A de D-04). El módulo no
 * persiste: el adaptador incrementa de forma atómica.
 */
final class EvaluadorVenta
{
    public function evaluar(
        LimiteVentas $limite,
        ContadorVentas $contador,
        int $montoCentavos,
    ): ResultadoVenta {
        if ($montoCentavos <= 0) {
            return ResultadoVenta::denegado('El monto debe ser positivo.');
        }

        if ($limite->moneda !== $contador->moneda) {
            return ResultadoVenta::denegado('La moneda de la venta no coincide con el límite.');
        }

        $restante = $contador->restante($limite);

        if ($montoCentavos > $restante) {
            return ResultadoVenta::denegado(
                'El límite acumulado no permite la venta.',
                $restante,
            );
        }

        return ResultadoVenta::permitido($restante - $montoCentavos);
    }
}
