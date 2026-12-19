<?php

namespace Lotto\Kernel\Cierre\Domain;

/**
 * Arqueo del período: diferencia entre el efectivo contado y el esperado.
 *
 * La diferencia se calcula por moneda y solo cuando esa moneda trae arqueo;
 * sin arqueo la diferencia queda nula.
 */
final class Arqueo
{
    /**
     * @return array{faltante_sobrante_bs: ?float, faltante_sobrante_usd: ?float}
     */
    public static function diferencias(
        ?float $arqueoBs,
        ?float $arqueoUsd,
        float $efectivoBs,
        float $efectivoUsd,
    ): array {
        return [
            'faltante_sobrante_bs' => $arqueoBs === null ? null : round($arqueoBs - $efectivoBs, 2),
            'faltante_sobrante_usd' => $arqueoUsd === null ? null : round($arqueoUsd - $efectivoUsd, 2),
        ];
    }
}
