<?php

namespace Lotto\Kernel\Tests\Auditoria;

use Lotto\Kernel\Auditoria\Domain\AccionAuditoria;
use Lotto\Kernel\Auditoria\Domain\SobreEventoAuditoria;
use Lotto\Kernel\Auditoria\Ports\PuertoGrabacionAuditoria;
use PHPUnit\Framework\TestCase;

final class AccionDePruebaPuerto implements AccionAuditoria
{
    public function __construct(private readonly string $valor) {}

    public function valor(): string
    {
        return $this->valor;
    }

    public function dominio(): string
    {
        return explode('.', $this->valor, 2)[0];
    }
}

/**
 * Grabador en memoria: demuestra que el puerto se puede implementar sin
 * framework ni persistencia, y que el sobre viaja íntegro por la frontera.
 */
final class GrabadorEnMemoria implements PuertoGrabacionAuditoria
{
    /** @var array<int, array{accion: string, sobre: SobreEventoAuditoria}> */
    public array $registrados = [];

    public function registrar(AccionAuditoria $accion, SobreEventoAuditoria $sobre): ?object
    {
        $this->registrados[] = ['accion' => $accion->valor(), 'sobre' => $sobre];

        return (object) ['persistido' => true];
    }

    public function registrarCritico(AccionAuditoria $accion, SobreEventoAuditoria $sobre): object
    {
        return $this->registrar($accion, $sobre);
    }

    public function registrarCriticoPersistido(AccionAuditoria $accion, SobreEventoAuditoria $sobre): object
    {
        return $this->registrar($accion, $sobre);
    }

    public function registrarMejorEsfuerzo(AccionAuditoria $accion, SobreEventoAuditoria $sobre): ?object
    {
        return $this->registrar($accion, $sobre);
    }

    public function registrarLote(AccionAuditoria $accion, iterable $sobres): int
    {
        $cantidad = 0;

        foreach ($sobres as $sobre) {
            $this->registrar($accion, $sobre);
            $cantidad++;
        }

        return $cantidad;
    }
}

final class PuertoGrabacionAuditoriaTest extends TestCase
{
    public function test_el_puerto_declara_las_vias_de_grabacion(): void
    {
        $metodos = array_map(
            static fn (\ReflectionMethod $metodo): string => $metodo->getName(),
            (new \ReflectionClass(PuertoGrabacionAuditoria::class))->getMethods(),
        );

        sort($metodos);

        $this->assertSame([
            'registrar',
            'registrarCritico',
            'registrarCriticoPersistido',
            'registrarLote',
            'registrarMejorEsfuerzo',
        ], $metodos);
    }

    public function test_el_sobre_viaja_integro_por_el_puerto(): void
    {
        $puerto = new GrabadorEnMemoria;
        $accion = new AccionDePruebaPuerto('banca.updated');
        $sobre = new SobreEventoAuditoria(action: $accion, eventUuid: 'uuid-1');

        $this->assertNotNull($puerto->registrar($accion, $sobre));
        $this->assertNotNull($puerto->registrarCritico($accion, $sobre));
        $this->assertNotNull($puerto->registrarCriticoPersistido($accion, $sobre));
        $this->assertNotNull($puerto->registrarMejorEsfuerzo($accion, $sobre));
        $this->assertSame(2, $puerto->registrarLote($accion, [$sobre, $sobre]));

        $this->assertCount(6, $puerto->registrados);
        $this->assertSame('banca.updated', $puerto->registrados[0]['accion']);
        $this->assertSame($sobre, $puerto->registrados[0]['sobre']);
    }
}
