<?php

namespace Lotto\Kernel\Entidades\Domain;

/**
 * Validación del RIF venezolano, incluido su dígito verificador módulo 11.
 *
 * Acepta el formato con guiones (`J-30468971-3`) o sin ellos (`J304689713`);
 * la letra puede venir en minúscula.
 */
final class RifVenezolano
{
    /**
     * Valor numérico de la letra del RIF según el algoritmo del SENIAT.
     *
     * @var array<string, int>
     */
    private const VALOR_LETRA = [
        'V' => 4,
        'E' => 8,
        'J' => 12,
        'C' => 12,
        'P' => 16,
        'G' => 20,
    ];

    /**
     * Pesos para los ocho dígitos del cuerpo del RIF.
     *
     * @var list<int>
     */
    private const PESOS = [3, 2, 7, 6, 5, 4, 3, 2];

    public static function esValido(string $rif): bool
    {
        if (preg_match('/^([VEJCPG])(?:-(\d{8})-|(\d{8}))(\d)$/i', $rif, $partes) !== 1) {
            return false;
        }

        $letra = strtoupper($partes[1]);
        $digitos = $partes[2] !== '' ? $partes[2] : $partes[3];

        return self::digitoVerificador($letra, $digitos) === (int) $partes[4];
    }

    public static function digitoVerificador(string $letra, string $digitos): int
    {
        $letra = strtoupper($letra);

        if (! isset(self::VALOR_LETRA[$letra]) || preg_match('/^\d{8}$/', $digitos) !== 1) {
            throw new \InvalidArgumentException('El RIF no tiene el formato esperado.');
        }

        $suma = self::VALOR_LETRA[$letra];

        foreach (self::PESOS as $indice => $peso) {
            $suma += ((int) $digitos[$indice]) * $peso;
        }

        $digito = 11 - ($suma % 11);

        return $digito >= 10 ? 0 : $digito;
    }
}
