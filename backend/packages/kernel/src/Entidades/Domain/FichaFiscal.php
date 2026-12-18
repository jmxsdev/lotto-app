<?php

namespace Lotto\Kernel\Entidades\Domain;

/**
 * Ficha fiscal de una entidad.
 *
 * `regimenFiscal` es opcional y se valida contra `CatalogoFichaFiscal`.
 */
final readonly class FichaFiscal
{
    /**
     * Claves aceptadas en snake_case y camelCase.
     *
     * @var array<string, true>
     */
    private const CAMPOS_VALIDOS = [
        'rif' => true,
        'razon_social' => true,
        'razonSocial' => true,
        'direccion_fiscal' => true,
        'direccionFiscal' => true,
        'pais' => true,
        'regimen_fiscal' => true,
        'regimenFiscal' => true,
    ];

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
        self::validarDatos($datos);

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

    /**
     * @param  array<string, mixed>  $datos
     */
    private static function validarDatos(array $datos): void
    {
        foreach ($datos as $clave => $valor) {
            if (! is_string($clave) || ! isset(self::CAMPOS_VALIDOS[$clave])) {
                throw new \InvalidArgumentException("Campo desconocido en la ficha fiscal: {$clave}");
            }

            if ($valor !== null && ! is_string($valor)) {
                throw new \InvalidArgumentException("El campo {$clave} de la ficha fiscal debe ser texto o nulo.");
            }
        }
    }

    private static function texto(?string $valor): ?string
    {
        if ($valor === null) {
            return null;
        }

        // Solo espacios en blanco visibles: los caracteres de control quedan
        // para que `ValidadorFicha` los rechace con 422.
        $texto = trim($valor, " \t\n\r");

        return $texto === '' ? null : $texto;
    }
}
