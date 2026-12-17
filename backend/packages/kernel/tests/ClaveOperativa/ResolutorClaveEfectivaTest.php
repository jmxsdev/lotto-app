<?php

namespace Lotto\Kernel\Tests\ClaveOperativa;

use Lotto\Kernel\ClaveOperativa\Domain\ResolutorClaveEfectiva;
use Lotto\Kernel\Participaciones\Domain\EntidadRef;
use PHPUnit\Framework\TestCase;

final class ResolutorClaveEfectivaTest extends TestCase
{
    public function test_gana_el_ancestro_mas_cercano_con_clave(): void
    {
        $resolutor = new ResolutorClaveEfectiva;
        $agencia = new EntidadRef('agencia', 3);
        $grupo = new EntidadRef('grupo', 2);
        $banca = new EntidadRef('banca', 1);

        $owner = $resolutor->resolver(
            [$agencia, $grupo, $banca],
            [$grupo->clave() => true, $banca->clave() => true],
        );

        $this->assertSame($grupo, $owner);
    }

    public function test_salta_ancestros_sin_clave(): void
    {
        $resolutor = new ResolutorClaveEfectiva;
        $agencia = new EntidadRef('agencia', 3);
        $grupo = new EntidadRef('grupo', 2);
        $banca = new EntidadRef('banca', 1);

        $owner = $resolutor->resolver(
            [$agencia, $grupo, $banca],
            [$banca->clave() => true],
        );

        $this->assertSame($banca, $owner);
    }

    public function test_sin_claves_o_cadena_vacia_devuelve_null(): void
    {
        $resolutor = new ResolutorClaveEfectiva;

        $this->assertNull($resolutor->resolver([], []));
        $this->assertNull($resolutor->resolver(
            [new EntidadRef('grupo', 2)],
            [],
        ));
    }
}
