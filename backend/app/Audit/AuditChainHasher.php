<?php

namespace App\Audit;

use Lotto\Kernel\Auditoria\Domain\CalculadorCadenaHash;

/**
 * Fachada de la app sobre el cálculo de la cadena de hash del kernel.
 *
 * Los bytes no cambian: el JSON canónico y el hash salen del dominio.
 */
final class AuditChainHasher
{
    private readonly CalculadorCadenaHash $calculador;

    public function __construct(?CalculadorCadenaHash $calculador = null)
    {
        $this->calculador = $calculador ?? new CalculadorCadenaHash;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    public function canonicalJson(array $row): string
    {
        return $this->calculador->jsonCanonico($row);
    }

    /**
     * @param  array<string, mixed>  $row
     */
    public function hash(?string $prevHash, array $row): string
    {
        return $this->calculador->hash($prevHash, $row);
    }

    /**
     * @param  array<string, mixed>  $row
     */
    public function verify(?string $prevHash, array $row, string $expectedHash): bool
    {
        return $this->calculador->verificar($prevHash, $row, $expectedHash);
    }
}
