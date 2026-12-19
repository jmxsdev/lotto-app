<?php

namespace Lotto\Kernel\Auditoria\Domain;

use InvalidArgumentException;
use Lotto\Kernel\Auditoria\Domain\Excepcion\AccionFueraDelCatalogo;
use Lotto\Kernel\Auditoria\Domain\Excepcion\TipoEntidadNoDefinido;

/**
 * Catálogo de acciones auditables: única fuente de metadatos.
 *
 * El catálogo base (`CatalogoAcciones::base()`) declara las acciones
 * compartidas por los módulos del kernel; cada aplicación agrega las suyas con
 * `con()`. Una acción que no está en el catálogo no puede llegar a la fila.
 */
final class CatalogoAcciones
{
    /**
     * @var array<string, AccionCatalogo>
     */
    private readonly array $entradas;

    /**
     * @param  array<int, AccionCatalogo>  $entradas
     */
    public function __construct(array $entradas)
    {
        $indexadas = [];

        foreach ($entradas as $entrada) {
            if (isset($indexadas[$entrada->accion])) {
                throw new InvalidArgumentException("La acción [{$entrada->accion}] ya está declarada en el catálogo.");
            }

            $indexadas[$entrada->accion] = $entrada;
        }

        $this->entradas = $indexadas;
    }

    public static function base(): self
    {
        return new self(CatalogoAccionesBase::entradas());
    }

    public function con(AccionCatalogo ...$entradas): self
    {
        return new self(array_merge(array_values($this->entradas), $entradas));
    }

    public function contiene(string $accion): bool
    {
        return isset($this->entradas[$accion]);
    }

    public function obtener(string $accion): AccionCatalogo
    {
        return $this->entradas[$accion]
            ?? throw new AccionFueraDelCatalogo("La acción [{$accion}] no pertenece al catálogo de auditoría.");
    }

    public function prioridadDe(string $accion): PrioridadAuditoria
    {
        return $this->obtener($accion)->prioridad;
    }

    public function politicaDe(string $accion): PoliticaMotivo
    {
        return $this->obtener($accion)->politicaMotivo;
    }

    public function motivoAutomaticoDe(string $accion): ?CodigoMotivo
    {
        return $this->obtener($accion)->motivoAutomatico;
    }

    public function tipoEntidadDe(string $accion): ?string
    {
        $entrada = $this->obtener($accion);

        if (! $entrada->tipoEntidadDefinido) {
            throw new TipoEntidadNoDefinido("La acción [{$accion}] no declara tipo de entidad por defecto.");
        }

        return $entrada->tipoEntidad;
    }

    /**
     * @return array<int, string>
     */
    public function acciones(): array
    {
        return array_keys($this->entradas);
    }
}
