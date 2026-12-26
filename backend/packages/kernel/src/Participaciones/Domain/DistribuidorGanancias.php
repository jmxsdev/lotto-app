<?php

namespace Lotto\Kernel\Participaciones\Domain;

/**
 * Reparte un monto por el árbol de participación.
 *
 * El monto recibido ya es la parte asignada a la raíz. Cada porcentaje de
 * hijo se aplica sobre el monto que recibió su padre: un hijo con 5% de un
 * padre que recibió 100.000 recibe 5.000, no 5% del total.
 *
 * El resultado es el monto RETENIDO por cada entidad: lo que le queda después
 * de repartir a sus hijos activos. Un hijo inactivo no recibe; su porcentaje
 * queda en el padre (escrow), tal como define el diseño.
 */
final class DistribuidorGanancias
{
    public function __construct(
        private readonly PoliticaParticipacion $politica = new PoliticaParticipacion,
    ) {}

    public function distribuir(Monto $ganancia, NodoParticipacion $raiz): Distribucion
    {
        $decision = $this->politica->validarNodo($raiz);

        if ($decision->esDenegado()) {
            throw new \InvalidArgumentException($decision->motivo() ?? 'Árbol de participación inválido.');
        }

        $asignaciones = [];
        $this->repartirNodo($ganancia, $raiz, $asignaciones);

        return new Distribucion($ganancia, $asignaciones);
    }

    /**
     * @param  AsignacionMonto[]  $asignaciones
     */
    private function repartirNodo(Monto $montoNodo, NodoParticipacion $nodo, array &$asignaciones): void
    {
        if ($montoNodo->centavos === 0) {
            $asignaciones[] = new AsignacionMonto(
                $nodo->entidad,
                new Monto(0, $montoNodo->moneda),
                $nodo->asignado,
                $nodo->activa,
            );

            return;
        }

        $hijosActivos = array_values(array_filter(
            $nodo->hijos,
            static fn (NodoParticipacion $hijo): bool => $hijo->activa,
        ));

        $buckets = [];

        foreach ($hijosActivos as $hijo) {
            $buckets[] = [
                'key' => $hijo->entidad->clave(),
                'bps' => $hijo->asignado->bps,
                'hijo' => $hijo,
            ];
        }

        $sumaHijosActivos = 0;

        foreach ($hijosActivos as $hijo) {
            $sumaHijosActivos += $hijo->asignado->bps;
        }

        // Los hijos inactivos no reciben: su porcentaje queda en el padre
        // (escrow), por eso el retenido se calcula contra los activos. La
        // base de cada nivel es siempre el 100% de lo que recibió el padre.
        $retenidoBps = Porcentaje::TOTAL_BPS - $sumaHijosActivos;

        if ($retenidoBps > 0) {
            $buckets[] = [
                'key' => '__retenido__:'.$nodo->entidad->clave(),
                'bps' => $retenidoBps,
                'hijo' => null,
            ];
        }

        $reparto = $this->repartirCentavos($montoNodo->centavos, Porcentaje::TOTAL_BPS, $buckets);

        $retenidoNodo = 0;

        foreach ($buckets as $bucket) {
            $montoBucket = $reparto[$bucket['key']] ?? 0;

            if ($bucket['hijo'] === null) {
                $retenidoNodo += $montoBucket;

                continue;
            }

            $this->repartirNodo(
                new Monto($montoBucket, $montoNodo->moneda),
                $bucket['hijo'],
                $asignaciones,
            );
        }

        foreach ($nodo->hijos as $hijo) {
            if (! $hijo->activa) {
                $asignaciones[] = new AsignacionMonto(
                    $hijo->entidad,
                    new Monto(0, $montoNodo->moneda),
                    $hijo->asignado,
                    false,
                );
            }
        }

        $asignaciones[] = new AsignacionMonto(
            $nodo->entidad,
            new Monto($retenidoNodo, $montoNodo->moneda),
            $nodo->asignado,
            $nodo->activa,
        );
    }

    /**
     * Largest remainder: reparte `montoCentavos` entre buckets con bps sobre
     * `totalBps`. El residuo va a los mayores restos; empate por clave.
     *
     * @param  array<int, array{key: string, bps: int}>  $buckets
     * @return array<string, int>
     */
    private function repartirCentavos(int $montoCentavos, int $totalBps, array $buckets): array
    {
        $resultado = [];
        $restos = [];
        $asignado = 0;

        foreach ($buckets as $bucket) {
            $numerador = $montoCentavos * $bucket['bps'];
            $base = intdiv($numerador, $totalBps);
            $resto = $numerador % $totalBps;

            $resultado[$bucket['key']] = $base;
            $restos[] = ['key' => $bucket['key'], 'resto' => $resto];
            $asignado += $base;
        }

        $faltante = $montoCentavos - $asignado;

        usort($restos, static function (array $a, array $b): int {
            return $b['resto'] <=> $a['resto'] ?: strcmp($a['key'], $b['key']);
        });

        for ($i = 0; $i < $faltante; $i++) {
            $resultado[$restos[$i]['key']]++;
        }

        return $resultado;
    }
}
