<?php

namespace Tests\Unit\Architecture;

use App\Models\Pago;
use Lotto\Kernel\Cierre\Domain\MetodoPago;
use PHPUnit\Framework\TestCase;

/**
 * El catálogo de métodos de pago del kernel es el dueño del vocabulario del
 * desglose; la app conserva su lista histórica. Si divergen (valores u
 * orden), el shape del cierre deja de ser estable.
 */
final class CatalogoMetodosPagoTest extends TestCase
{
    public function test_catalogo_del_kernel_y_metodos_de_pago_no_divergen(): void
    {
        $this->assertSame(
            Pago::METODOS_PAGO,
            MetodoPago::catalogo(),
            'El catálogo del kernel y Pago::METODOS_PAGO deben tener los mismos valores en el mismo orden.',
        );
    }

    public function test_todo_metodo_de_pago_tiene_caso_en_el_catalogo_del_kernel(): void
    {
        foreach (Pago::METODOS_PAGO as $metodo) {
            $this->assertNotNull(
                MetodoPago::tryFrom($metodo),
                "El método de pago [{$metodo}] no existe en el catálogo del kernel.",
            );
        }
    }
}
