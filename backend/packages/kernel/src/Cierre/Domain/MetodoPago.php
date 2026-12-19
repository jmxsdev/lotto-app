<?php

namespace Lotto\Kernel\Cierre\Domain;

/**
 * Catálogo cerrado de métodos de pago del desglose del cierre.
 *
 * El orden del catálogo es parte del contrato: el shape del desglose expone
 * siempre estos métodos, en esta misma secuencia.
 */
enum MetodoPago: string
{
    case Efectivo = 'efectivo';

    case Transferencia = 'transferencia';

    case PagoMovil = 'pago_movil';

    case PuntoVenta = 'punto_venta';

    /**
     * @return list<string>
     */
    public static function catalogo(): array
    {
        return array_map(
            static fn (self $metodo): string => $metodo->value,
            self::cases(),
        );
    }
}
