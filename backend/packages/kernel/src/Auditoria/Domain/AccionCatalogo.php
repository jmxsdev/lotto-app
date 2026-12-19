<?php

namespace Lotto\Kernel\Auditoria\Domain;

/**
 * Entrada del catálogo de acciones auditables: valor versionado y metadatos.
 *
 * `tipoEntidadDefinido = false` modela las acciones polimórficas que no tienen
 * tipo de entidad por defecto: el llamante debe declararlo y el catálogo no
 * inventa uno.
 */
final readonly class AccionCatalogo
{
    public function __construct(
        public string $accion,
        public PrioridadAuditoria $prioridad,
        public PoliticaMotivo $politicaMotivo,
        public ?string $tipoEntidad = null,
        public ?CodigoMotivo $motivoAutomatico = null,
        public bool $tipoEntidadDefinido = true,
    ) {}
}
