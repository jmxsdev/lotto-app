<?php

namespace App\Support\Scope;

use App\Models\Agencia;
use App\Models\Banca;
use App\Models\Grupo;
use App\Models\Taquilla;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/**
 * Ámbito de negocio de un usuario: los identificadores de banca, grupo,
 * agencia y taquilla que le corresponden por operar una entidad del árbol.
 *
 * La única fuente es el operador activo del usuario y la cadena de ancestros
 * de la entidad que opera. Un usuario sin operador activo no tiene ámbito,
 * aunque su fila cargue columnas de proyección: esas columnas no se leen.
 *
 * Un operador de master o super master no tiene niveles de negocio, así que
 * su ámbito es vacío.
 */
final class AmbitoDeUsuario
{
    private function __construct(
        private readonly ?int $bancaId,
        private readonly ?int $grupoId,
        private readonly ?int $agenciaId,
        private readonly ?int $taquillaId,
    ) {}

    public static function desdeOperador(?User $user): self
    {
        $entidad = $user?->operador?->entidad;

        if (! $entidad instanceof Model) {
            return new self(null, null, null, null);
        }

        return match (true) {
            $entidad instanceof Banca => new self(
                self::entero($entidad->id),
                null,
                null,
                null,
            ),
            $entidad instanceof Grupo => new self(
                self::entero($entidad->banca_id),
                self::entero($entidad->id),
                null,
                null,
            ),
            $entidad instanceof Agencia => new self(
                self::entero($entidad->grupo?->banca_id),
                self::entero($entidad->grupo_id),
                self::entero($entidad->id),
                null,
            ),
            $entidad instanceof Taquilla => self::desdeTaquilla($entidad),
            default => new self(null, null, null, null),
        };
    }

    private static function desdeTaquilla(Taquilla $taquilla): self
    {
        $grupo = $taquilla->agencia?->grupo ?? $taquilla->grupo;

        return new self(
            self::entero($grupo?->banca_id),
            self::entero($taquilla->grupo_id ?? $grupo?->id),
            self::entero($taquilla->agencia_id),
            self::entero($taquilla->id),
        );
    }

    private static function entero(mixed $valor): ?int
    {
        return $valor === null ? null : (int) $valor;
    }

    public function bancaId(): ?int
    {
        return $this->bancaId;
    }

    public function grupoId(): ?int
    {
        return $this->grupoId;
    }

    public function agenciaId(): ?int
    {
        return $this->agenciaId;
    }

    public function taquillaId(): ?int
    {
        return $this->taquillaId;
    }
}
