<?php

namespace Lotto\Kernel\Auditoria\Domain;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use JsonException;
use Lotto\Kernel\Auditoria\Domain\Excepcion\FilaNoCodificable;

/**
 * JSON canónico y cadena de hash de las filas de auditoría.
 *
 * Funciones puras: sin base de datos ni estado mutable. Las claves se ordenan
 * recursivamente para que la misma fila lógica produzca siempre los mismos
 * bytes, sin importar el orden de inserción; el hash es
 * `sha256(prev_hash . "\n" . json_canónico)`.
 */
final class CalculadorCadenaHash
{
    /**
     * @param  array<string, mixed>  $fila
     */
    public function jsonCanonico(array $fila): string
    {
        try {
            return json_encode(
                $this->canonicalizar($fila),
                JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
            );
        } catch (JsonException $excepcion) {
            throw new FilaNoCodificable('Unable to encode the audit row as canonical JSON.', 0, $excepcion);
        }
    }

    /**
     * @param  array<string, mixed>  $fila
     */
    public function hash(?string $hashPrevio, array $fila): string
    {
        return hash('sha256', ($hashPrevio ?? '')."\n".$this->jsonCanonico($fila));
    }

    /**
     * @param  array<string, mixed>  $fila
     */
    public function verificar(?string $hashPrevio, array $fila, string $hashEsperado): bool
    {
        return hash_equals($hashEsperado, $this->hash($hashPrevio, $fila));
    }

    private function canonicalizar(mixed $valor): mixed
    {
        if ($valor instanceof DateTimeInterface) {
            return DateTimeImmutable::createFromInterface($valor)
                ->setTimezone(new DateTimeZone('UTC'))
                ->format('Y-m-d\TH:i:s\Z');
        }

        if (! is_array($valor)) {
            return $valor;
        }

        if (! $this->esAsociativo($valor)) {
            return array_map(fn (mixed $item): mixed => $this->canonicalizar($item), $valor);
        }

        ksort($valor, SORT_STRING);

        foreach ($valor as $clave => $item) {
            $valor[$clave] = $this->canonicalizar($item);
        }

        return $valor;
    }

    /**
     * @param  array<array-key, mixed>  $valor
     */
    private function esAsociativo(array $valor): bool
    {
        if ($valor === []) {
            return false;
        }

        return array_keys($valor) !== range(0, count($valor) - 1);
    }
}
