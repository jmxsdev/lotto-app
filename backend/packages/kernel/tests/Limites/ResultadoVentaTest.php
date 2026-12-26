<?php

namespace Lotto\Kernel\Tests\Limites;

use Lotto\Kernel\Limites\Domain\ResultadoVenta;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ResultadoVentaTest extends TestCase
{
    public function test_denegado_conserva_motivo_y_restante(): void
    {
        $resultado = ResultadoVenta::denegado('El límite acumulado no permite la venta.', 400);

        $this->assertFalse($resultado->esPermitido());
        $this->assertSame('El límite acumulado no permite la venta.', $resultado->motivo);
        $this->assertSame(400, $resultado->restanteCentavos);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function motivosVacios(): array
    {
        return [
            'cadena vacía' => [''],
            'sólo espacios' => ['   '],
        ];
    }

    #[DataProvider('motivosVacios')]
    public function test_denegado_rechaza_motivo_vacio(string $motivo): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('El motivo de la denegación no puede estar vacío.');

        ResultadoVenta::denegado($motivo);
    }
}
