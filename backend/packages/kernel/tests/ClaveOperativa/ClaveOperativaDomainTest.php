<?php

namespace Lotto\Kernel\Tests\ClaveOperativa;

use DateTimeImmutable;
use InvalidArgumentException;
use Lotto\Kernel\ClaveOperativa\Domain\EstadoIntentos;
use Lotto\Kernel\ClaveOperativa\Domain\FormatoClave;
use Lotto\Kernel\ClaveOperativa\Domain\PoliticaIntentos;
use PHPUnit\Framework\TestCase;

final class ClaveOperativaDomainTest extends TestCase
{
    public function test_formato_pin_acepta_de_4_a_8_digitos(): void
    {
        $formato = FormatoClave::pin();

        foreach (['1234', '12345', '12345678'] as $valida) {
            $this->assertTrue($formato->validar($valida), "Debe aceptar {$valida}.");
        }

        foreach (['123', '123456789', '12ab56', ''] as $invalida) {
            $this->assertFalse($formato->validar($invalida), "Debe rechazar '{$invalida}'.");
        }

        $this->assertSame('PIN numérico de 4 a 8 dígitos.', $formato->descripcion());
    }

    public function test_formato_rechaza_rangos_invalidos(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new FormatoClave(0, 8);
    }

    public function test_politica_bloquea_al_llegar_al_maximo_de_intentos(): void
    {
        $politica = new PoliticaIntentos(5, 15);
        $ahora = new DateTimeImmutable('2026-12-10 10:00:00');
        $estado = new EstadoIntentos;

        for ($intento = 1; $intento <= 4; $intento++) {
            $estado = $politica->registrarFallo($estado, $ahora);
            $this->assertSame($intento, $estado->intentos);
            $this->assertNull($estado->bloqueadaHasta);
        }

        $estado = $politica->registrarFallo($estado, $ahora);

        $this->assertSame(5, $estado->intentos);
        $this->assertSame(
            $ahora->modify('+15 minutes')->format('c'),
            $estado->bloqueadaHasta?->format('c'),
        );
        $this->assertSame(0, $politica->restantes($estado));
    }

    public function test_politica_evalua_bloqueo_activo_y_vencido(): void
    {
        $politica = new PoliticaIntentos(5, 15);
        $ahora = new DateTimeImmutable('2026-12-10 10:00:00');

        $activo = new EstadoIntentos(5, $ahora->modify('+10 minutes'));
        $this->assertSame($activo, $politica->evaluar($activo, $ahora));

        $vencido = new EstadoIntentos(5, $ahora->modify('-1 minute'));
        $reanudado = $politica->evaluar($vencido, $ahora);

        $this->assertSame(0, $reanudado->intentos);
        $this->assertNull($reanudado->bloqueadaHasta);
    }

    public function test_exito_y_restantes(): void
    {
        $politica = new PoliticaIntentos(5, 15);
        $estado = new EstadoIntentos(3);

        $this->assertSame(2, $politica->restantes($estado));
        $this->assertSame(0, $politica->registrarExito()->intentos);
    }
}
