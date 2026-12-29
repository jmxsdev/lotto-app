<?php

namespace App\Audit;

use Lotto\Kernel\Auditoria\Domain\AlcanceEventoAuditoria;

/**
 * Alcance jerárquico desnormalizado de un evento de auditoría.
 *
 * Es el alcance del dominio del kernel con los nombres históricos de la app:
 * las reglas (fusión, vacío, columnas) son las del kernel.
 */
final readonly class AuditScope extends AlcanceEventoAuditoria
{
    /**
     * Merge scopes; non-null values from later scopes win.
     */
    public function merge(self ...$others): self
    {
        return parent::fusionar(...$others);
    }

    public function isEmpty(): bool
    {
        return $this->estaVacio();
    }

    /**
     * @return array{banca_id: int|null, grupo_id: int|null, agencia_id: int|null, taquilla_id: int|null}
     */
    public function toArray(): array
    {
        return $this->aArray();
    }
}
