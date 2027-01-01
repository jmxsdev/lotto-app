<?php

namespace Lotto\Kernel\Entidades\Domain;

/**
 * Validador puro de fichas de entidad.
 *
 * El patrón de RIF y los campos requeridos por tipo son inyectables para que
 * el otro sistema pueda usar otra regla fiscal sin tocar el kernel.
 */
final class ValidadorFicha
{
    /**
     * Longitud máxima por campo (diseño 2.2: longitud y caracteres permitidos).
     *
     * @var array<string, int>
     */
    private const LONGITUDES = [
        'nombre' => 255,
        'codigo' => 64,
        'email' => 254,
        'telefono' => 20,
        'direccion' => 255,
        'estado' => 100,
        'municipio' => 100,
        'rif' => 20,
        'razon_social' => 255,
        'direccion_fiscal' => 255,
        'pais' => 100,
        'regimen_fiscal' => 100,
    ];

    /**
     * @param  array<string, list<string>>  $requeridosPorTipo  campos obligatorios por tipo de entidad
     */
    public function __construct(
        private readonly string $rifPattern = '/^[VEJG]-?\d{8}-?\d$/i',
        private readonly array $requeridosPorTipo = [],
    ) {}

    public function validarContacto(FichaContacto $contacto): ResultadoValidacion
    {
        $errores = [];

        if ($contacto->email !== null && filter_var($contacto->email, FILTER_VALIDATE_EMAIL) === false) {
            $errores['email'] = 'El email no es válido.';
        }

        if ($contacto->telefono !== null && preg_match('/^[0-9+\-\s()]{7,20}$/', $contacto->telefono) !== 1) {
            $errores['telefono'] = 'El teléfono no es válido.';
        }

        return $errores === []
            ? ResultadoValidacion::valido()
            : ResultadoValidacion::invalido($errores);
    }

    public function validarFiscal(FichaFiscal $fiscal): ResultadoValidacion
    {
        $errores = [];

        if ($fiscal->rif !== null && preg_match($this->rifPattern, $fiscal->rif) !== 1) {
            $errores['rif'] = 'El RIF no es válido.';
        }

        return $errores === []
            ? ResultadoValidacion::valido()
            : ResultadoValidacion::invalido($errores);
    }

    public function validarPerfil(PerfilEntidad $perfil, ?string $tipo = null): ResultadoValidacion
    {
        $errores = [];

        if (trim($perfil->nombre) === '') {
            $errores['nombre'] = 'El nombre es obligatorio.';
        }

        if (trim($perfil->codigo) === '') {
            $errores['codigo'] = 'El código es obligatorio.';
        }

        $errores += $this->validarContacto($perfil->contacto)->errores();
        $errores += $this->validarFiscal($perfil->fiscal)->errores();

        $campos = $this->campos($perfil);

        foreach ($campos as $campo => $valor) {
            if ($valor === null || isset($errores[$campo])) {
                continue;
            }

            if (preg_match('/[\x00-\x1F\x7F]/', $valor) === 1) {
                $errores[$campo] = 'El campo contiene caracteres no permitidos.';
            } elseif (mb_strlen($valor) > self::LONGITUDES[$campo]) {
                $errores[$campo] = 'El campo supera la longitud máxima permitida.';
            }
        }

        if ($tipo !== null) {
            foreach ($this->requeridosPorTipo[$tipo] ?? [] as $campo) {
                if (($campos[$campo] ?? null) === null) {
                    $errores[$campo] = 'El campo es obligatorio para este tipo de entidad.';
                }
            }
        }

        return $errores === []
            ? ResultadoValidacion::valido()
            : ResultadoValidacion::invalido($errores);
    }

    /**
     * @return array<string, ?string>
     */
    private function campos(PerfilEntidad $perfil): array
    {
        return [
            'nombre' => $perfil->nombre,
            'codigo' => $perfil->codigo,
            'email' => $perfil->contacto->email,
            'telefono' => $perfil->contacto->telefono,
            'direccion' => $perfil->contacto->direccion,
            'estado' => $perfil->contacto->estado,
            'municipio' => $perfil->contacto->municipio,
            'rif' => $perfil->fiscal->rif,
            'razon_social' => $perfil->fiscal->razonSocial,
            'direccion_fiscal' => $perfil->fiscal->direccionFiscal,
            'pais' => $perfil->fiscal->pais,
            'regimen_fiscal' => $perfil->fiscal->regimenFiscal,
        ];
    }
}
