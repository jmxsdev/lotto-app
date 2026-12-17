<?php

namespace Lotto\Kernel\Tests\Configuracion;

use Lotto\Kernel\Configuracion\Domain\ModoHerencia;
use Lotto\Kernel\Configuracion\Domain\ParametroConfiguracion;
use PHPUnit\Framework\TestCase;

final class CatalogoConfiguracionTest extends TestCase
{
    public function test_parametros_de_entidad_solo_incluyen_monedas_vigencia_y_tiempo(): void
    {
        $claves = array_map(
            static fn (ParametroConfiguracion $parametro): string => $parametro->value,
            ParametroConfiguracion::cases(),
        );

        $this->assertSame(
            ['monedas_permitidas', 'vigencia_premios', 'tiempo_eliminacion'],
            $claves,
        );
    }

    public function test_modos_de_herencia_disponibles_son_subset_y_techo(): void
    {
        $modos = array_map(
            static fn (ModoHerencia $modo): string => $modo->value,
            ModoHerencia::cases(),
        );

        $this->assertSame(['subset', 'techo'], $modos);
    }
}
