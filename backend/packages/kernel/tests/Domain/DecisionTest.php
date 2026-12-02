<?php

namespace Lotto\Kernel\Tests\Domain;

use Lotto\Kernel\Jerarquia\Domain\Decision;
use PHPUnit\Framework\TestCase;

final class DecisionTest extends TestCase
{
    public function test_permitido_no_tiene_motivo(): void
    {
        $decision = Decision::permitido();

        $this->assertTrue($decision->esPermitido());
        $this->assertFalse($decision->esDenegado());
        $this->assertNull($decision->motivo());
    }

    public function test_denegado_conserva_el_motivo(): void
    {
        $decision = Decision::denegado('fuera de alcance');

        $this->assertFalse($decision->esPermitido());
        $this->assertTrue($decision->esDenegado());
        $this->assertSame('fuera de alcance', $decision->motivo());
    }

    public function test_denegado_rechaza_motivo_vacio(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        Decision::denegado('   ');
    }
}
