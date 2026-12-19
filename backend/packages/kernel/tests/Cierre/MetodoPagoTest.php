<?php

namespace Lotto\Kernel\Tests\Cierre;

use Lotto\Kernel\Cierre\Domain\MetodoPago;
use PHPUnit\Framework\TestCase;

final class MetodoPagoTest extends TestCase
{
    public function test_catalogo_expone_los_cuatro_metodos_en_orden(): void
    {
        $this->assertSame(
            ['efectivo', 'transferencia', 'pago_movil', 'punto_venta'],
            MetodoPago::catalogo(),
        );
    }

    public function test_catalogo_coincide_con_los_valores_del_enum(): void
    {
        $this->assertSame(
            array_map(static fn (MetodoPago $metodo): string => $metodo->value, MetodoPago::cases()),
            MetodoPago::catalogo(),
        );
    }

    public function test_efectivo_es_el_metodo_por_defecto_del_catalogo(): void
    {
        $this->assertSame('efectivo', MetodoPago::catalogo()[0]);
    }
}
