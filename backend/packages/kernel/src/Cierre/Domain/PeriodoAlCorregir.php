<?php

namespace Lotto\Kernel\Cierre\Domain;

use DateTimeInterface;

/**
 * Período de un cierre ya emitido, conservado al corregirlo.
 *
 * Corregir recalcula el mismo período: las fechas no se mueven. El arqueo se
 * resuelve por moneda según el payload: presente actualiza, `null` presente
 * limpia, ausente conserva el valor actual.
 */
final readonly class PeriodoAlCorregir
{
    private const MONEDAS = ['arqueo_efectivo_bs', 'arqueo_efectivo_usd'];

    /**
     * @param  array{arqueo_efectivo_bs: ?float, arqueo_efectivo_usd: ?float}  $arqueoActual
     */
    private function __construct(
        public DateTimeInterface $fechaInicio,
        public DateTimeInterface $fechaFin,
        private array $arqueoActual,
    ) {}

    /**
     * @param  array<string, mixed>  $fila
     */
    public static function deFila(array $fila): self
    {
        return new self(
            $fila['fecha_inicio'],
            $fila['fecha_fin'],
            [
                'arqueo_efectivo_bs' => self::aFloatONulo($fila['arqueo_efectivo_bs'] ?? null),
                'arqueo_efectivo_usd' => self::aFloatONulo($fila['arqueo_efectivo_usd'] ?? null),
            ],
        );
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{arqueo_efectivo_bs: ?float, arqueo_efectivo_usd: ?float}
     */
    public function resolverArqueo(array $payload): array
    {
        $resuelto = $this->arqueoActual;

        foreach (self::MONEDAS as $moneda) {
            if (array_key_exists($moneda, $payload)) {
                $resuelto[$moneda] = self::aFloatONulo($payload[$moneda]);
            }
        }

        return $resuelto;
    }

    private static function aFloatONulo(mixed $valor): ?float
    {
        return $valor === null ? null : (float) $valor;
    }
}
