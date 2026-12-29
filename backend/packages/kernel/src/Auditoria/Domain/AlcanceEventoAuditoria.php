<?php

namespace Lotto\Kernel\Auditoria\Domain;

/**
 * Alcance jerárquico desnormalizado de un evento de auditoría.
 *
 * `null` en un nivel significa «sin alcance en ese nivel»; `null` en todos
 * significa evento global. Al fusionar, el valor no nulo más reciente gana.
 */
readonly class AlcanceEventoAuditoria
{
    public function __construct(
        public ?int $bancaId = null,
        public ?int $grupoId = null,
        public ?int $agenciaId = null,
        public ?int $taquillaId = null,
    ) {}

    public function fusionar(self ...$otros): static
    {
        $fusionado = $this;

        foreach ($otros as $otro) {
            $fusionado = new static(
                bancaId: $otro->bancaId ?? $fusionado->bancaId,
                grupoId: $otro->grupoId ?? $fusionado->grupoId,
                agenciaId: $otro->agenciaId ?? $fusionado->agenciaId,
                taquillaId: $otro->taquillaId ?? $fusionado->taquillaId,
            );
        }

        return $fusionado;
    }

    public function estaVacio(): bool
    {
        return $this->bancaId === null
            && $this->grupoId === null
            && $this->agenciaId === null
            && $this->taquillaId === null;
    }

    /**
     * @return array{banca_id: int|null, grupo_id: int|null, agencia_id: int|null, taquilla_id: int|null}
     */
    public function aArray(): array
    {
        return [
            'banca_id' => $this->bancaId,
            'grupo_id' => $this->grupoId,
            'agencia_id' => $this->agenciaId,
            'taquilla_id' => $this->taquillaId,
        ];
    }
}
