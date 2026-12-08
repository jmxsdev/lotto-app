<?php

namespace Lotto\Kernel\Entidades\Domain;

/**
 * Validador puro de fichas de entidad.
 *
 * El patrón de RIF es inyectable para que el otro sistema pueda usar otra
 * regla fiscal sin tocar el kernel.
 */
final class ValidadorFicha
{
    public function __construct(
        private readonly string $rifPattern = '/^[VEJG]-?\d{8}-?\d$/i',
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

    public function validarPerfil(PerfilEntidad $perfil): ResultadoValidacion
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

        return $errores === []
            ? ResultadoValidacion::valido()
            : ResultadoValidacion::invalido($errores);
    }
}
