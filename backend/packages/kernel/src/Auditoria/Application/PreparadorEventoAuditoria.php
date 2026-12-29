<?php

namespace Lotto\Kernel\Auditoria\Application;

use Lotto\Kernel\Auditoria\Domain\AccionAuditoria;
use Lotto\Kernel\Auditoria\Domain\AccionCatalogo;
use Lotto\Kernel\Auditoria\Domain\ActorAuditoria;
use Lotto\Kernel\Auditoria\Domain\ActorResuelto;
use Lotto\Kernel\Auditoria\Domain\AlcanceEventoAuditoria;
use Lotto\Kernel\Auditoria\Domain\CatalogoAcciones;
use Lotto\Kernel\Auditoria\Domain\CodigoMotivo;
use Lotto\Kernel\Auditoria\Domain\Excepcion\EventoInvalido;
use Lotto\Kernel\Auditoria\Domain\RedactorDatosSensibles;
use Lotto\Kernel\Auditoria\Domain\SobreEventoAuditoria;

/**
 * Deja un evento listo para persistir: valida la acción contra el catálogo,
 * resuelve el motivo según la política, redacta las cargas y normaliza el
 * actor y el transporte.
 *
 * No resuelve quién es el actor ni de dónde vienen la IP y el agente: eso es
 * de la aplicación. Tampoco persiste ni hashea. Cuando la aplicación no aporta
 * transporte, se conserva el que ya venía en el sobre de entrada.
 */
final class PreparadorEventoAuditoria
{
    public function __construct(
        private readonly CatalogoAcciones $catalogo,
        private readonly RedactorDatosSensibles $redactor,
    ) {}

    /**
     * @param  array<string, mixed>  $contextoAdicional
     */
    public function preparar(
        AccionAuditoria $accion,
        SobreEventoAuditoria $entrada,
        ActorResuelto $actor,
        array $contextoAdicional = [],
        ?string $ip = null,
        ?string $agenteUsuario = null,
    ): SobreEventoAuditoria {
        $entradaCatalogo = $this->catalogo->obtener($accion->valor());

        if ($accion->valor() !== $entrada->action->valor()) {
            throw new EventoInvalido('action', 'La acción del evento no coincide.');
        }

        $contexto = array_merge($entrada->context, $contextoAdicional);
        $requestId = $entrada->requestId ?? ($contexto['request_id'] ?? null);
        $jobId = $entrada->jobId ?? ($contexto['job_id'] ?? null);
        $motivo = $this->resolverMotivo($entradaCatalogo, $entrada, $contexto);

        unset($contexto['request_id'], $contexto['job_id'], $contexto['reason_code'], $contexto['reason_text']);

        return new SobreEventoAuditoria(
            action: $accion,
            eventUuid: $entrada->eventUuid,
            schemaVersion: $entrada->schemaVersion,
            occurredAt: $entrada->occurredAt,
            actorType: $this->resolverTipoActor($actor->tipo),
            actorId: $actor->id,
            actorLabel: $this->truncar($this->enmascararEtiqueta($actor->etiqueta), 191),
            actorRoles: $actor->roles,
            entityType: $entrada->entityType ?? $this->catalogo->tipoEntidadDe($accion->valor()),
            entityId: $entrada->entityId,
            scope: $entrada->scope ?? new AlcanceEventoAuditoria,
            before: $entrada->before === null ? null : $this->redactor->redactar($entrada->before),
            after: $entrada->after === null ? null : $this->redactor->redactar($entrada->after),
            context: $this->redactor->redactar($contexto),
            reasonCode: $motivo['codigo'],
            reasonText: $motivo['texto'],
            ip: $ip ?? $entrada->ip,
            userAgent: $this->truncar($agenteUsuario ?? $entrada->userAgent, 512),
            requestId: is_string($requestId) ? $requestId : null,
            jobId: is_string($jobId) ? $jobId : null,
        );
    }

    /**
     * @param  array<string, mixed>  $contexto
     * @return array{codigo: ?string, texto: ?string}
     */
    private function resolverMotivo(AccionCatalogo $entradaCatalogo, SobreEventoAuditoria $entrada, array $contexto): array
    {
        $codigo = $entrada->reasonCode ?? ($contexto['reason_code'] ?? null);
        $texto = $entrada->reasonText ?? ($contexto['reason_text'] ?? null);

        if ($codigo !== null && (! is_string($codigo) || CodigoMotivo::tryFrom($codigo) === null)) {
            throw new EventoInvalido('reason_code', 'El motivo no es válido.');
        }

        $politica = $entradaCatalogo->politicaMotivo;

        if ($politica->esRequerida() && ($codigo === null || $codigo === '')) {
            throw new EventoInvalido('reason_code', 'El motivo es requerido para esta acción.');
        }

        if ($politica->esAutomatica() && ($codigo === null || $codigo === '')) {
            $codigo = $entradaCatalogo->motivoAutomatico?->value;
        }

        return [
            'codigo' => $codigo !== '' ? $codigo : null,
            'texto' => $this->redactor->redactarMotivo($texto),
        ];
    }

    /**
     * El tipo de actor viaja como string desde la capa de aplicación: solo los
     * valores del conjunto cerrado se aceptan, para no atribuir a un usuario un
     * evento de sistema o de dispositivo mal tipado.
     */
    private function resolverTipoActor(string $tipo): ActorAuditoria
    {
        $tipoActor = ActorAuditoria::tryFrom($tipo);

        if ($tipoActor === null) {
            throw new EventoInvalido('actor_type', 'El tipo de actor no es válido.');
        }

        return $tipoActor;
    }

    /**
     * La etiqueta de actor con `@` se enmascara como correo; las etiquetas de
     * sistema (`system:*`, `job:*`, `command:*`) nunca llevan `@`.
     */
    private function enmascararEtiqueta(?string $etiqueta): ?string
    {
        if ($etiqueta === null || ! str_contains($etiqueta, '@')) {
            return $etiqueta;
        }

        return $this->redactor->enmascararCorreo($etiqueta);
    }

    private function truncar(?string $valor, int $maximo): ?string
    {
        if ($valor === null) {
            return null;
        }

        $valor = trim($valor);

        return $valor !== '' ? mb_substr($valor, 0, $maximo) : null;
    }
}
