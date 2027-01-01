<?php

namespace Lotto\Kernel\Entidades\Domain;

/**
 * Ficha fiscal de una entidad.
 *
 * `regimenFiscal` queda como campo opcional; sus valores se definen cuando el
 * otro sistema confirme el contrato (D-11).
 */
final readonly class FichaFiscal
{
    public function __construct(
        public ?string $rif = null,
        public ?string $razonSocial = null,
        public ?string $direccionFiscal = null,
        public ?string $pais = null,
        public ?string $regimenFiscal = null,
    ) {}

    /**
     * @param  array<string, mixed>  $datos
     */
    public static function desde(array $datos): self
    {
        return new self(
            rif: self::texto($datos['rif'] ?? null),
            razonSocial: self::texto($datos['razon_social'] ?? $datos['razonSocial'] ?? null),
            direccionFiscal: self::texto($datos['direccion_fiscal'] ?? $datos['direccionFiscal'] ?? null),
            pais: self::texto($datos['pais'] ?? null),
            regimenFiscal: self::texto($datos['regimen_fiscal'] ?? $datos['regimenFiscal'] ?? null),
        );
    }

    /**
     * @return array<string, string|null>
     */
    public function aArray(): array
    {
        return [
            'rif' => $this->rif,
            'razon_social' => $this->razonSocial,
            'direccion_fiscal' => $this->direccionFiscal,
            'pais' => $this->pais,
            'regimen_fiscal' => $this->regimenFiscal,
        ];
    }

    private static function texto(mixed $valor): ?string
    {
        if ($valor === null) {
            return null;
        }

        // Solo espacios en blanco visibles: los caracteres de control quedan
        // para que `ValidadorFicha` los rechace con 422.
        $texto = trim((string) $valor, " \t\n\r");

        return $texto === '' ? null : $texto;
    }
}
