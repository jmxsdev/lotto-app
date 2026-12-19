<?php

namespace Lotto\Kernel\Cierre\Domain;

/**
 * Desglose por método de pago y moneda del período cerrado.
 *
 * Shape fijo: los métodos del catálogo siempre están presentes en ambas
 * monedas. El monto en dólares se contabiliza íntegro bajo `efectivo`,
 * aunque el pago se haya registrado con otro método. Un método desconocido
 * conserva su propio bucket para no perder el monto.
 */
final class DesgloseMetodos
{
    /**
     * @param  iterable<array{metodo_pago: ?string, bs: float|int|string|null, usd: float|int|string|null}>  $ventas
     * @param  iterable<array{metodo_pago: ?string, bs: float|int|string|null, usd: float|int|string|null}>  $egresos
     * @return array<string, array<string, array{ventas: float|int, egresos: float|int, efectivo: float}>>
     */
    public static function armar(iterable $ventas, iterable $egresos): array
    {
        $desglose = self::vacio();

        foreach ($ventas as $fila) {
            $metodo = self::metodoDe($fila);
            self::sumar($desglose['bs'], $metodo, 'ventas', (float) ($fila['bs'] ?? 0));
            self::sumar($desglose['usd'], MetodoPago::Efectivo->value, 'ventas', (float) ($fila['usd'] ?? 0));
        }

        foreach ($egresos as $fila) {
            $metodo = self::metodoDe($fila);
            self::sumar($desglose['bs'], $metodo, 'egresos', (float) ($fila['bs'] ?? 0));
            self::sumar($desglose['usd'], MetodoPago::Efectivo->value, 'egresos', (float) ($fila['usd'] ?? 0));
        }

        foreach ($desglose as $moneda => $metodos) {
            foreach ($metodos as $metodo => $montos) {
                $desglose[$moneda][$metodo]['efectivo'] = round($montos['ventas'] - $montos['egresos'], 2);
            }
        }

        return $desglose;
    }

    /**
     * @return array<string, array<string, array{ventas: int, egresos: int, efectivo: float}>>
     */
    private static function vacio(): array
    {
        $desglose = [];

        foreach (['bs', 'usd'] as $moneda) {
            $desglose[$moneda] = [];

            foreach (MetodoPago::catalogo() as $metodo) {
                $desglose[$moneda][$metodo] = ['ventas' => 0, 'egresos' => 0, 'efectivo' => 0];
            }
        }

        return $desglose;
    }

    /**
     * @param  array{metodo_pago: ?string, bs: float|int|string|null, usd: float|int|string|null}  $fila
     */
    private static function metodoDe(array $fila): string
    {
        $metodo = $fila['metodo_pago'] ?? null;

        return $metodo === null || $metodo === '' ? MetodoPago::Efectivo->value : $metodo;
    }

    /**
     * @param  array<string, array{ventas: float|int, egresos: float|int, efectivo: float}>  $moneda
     */
    private static function sumar(array &$moneda, string $metodo, string $concepto, float $monto): void
    {
        if (! isset($moneda[$metodo])) {
            $moneda[$metodo] = ['ventas' => 0, 'egresos' => 0, 'efectivo' => 0];
        }

        $moneda[$metodo][$concepto] += $monto;
    }
}
