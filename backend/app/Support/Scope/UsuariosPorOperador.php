<?php

namespace App\Support\Scope;

use App\Models\Agencia;
use App\Models\Grupo;
use App\Models\Taquilla;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * Traduce una entidad del árbol al conjunto de usuarios que la operan.
 *
 * El vínculo de un usuario con el árbol es su operador activo: este es el
 * único lugar donde se resuelve qué usuarios caen dentro de una banca, un
 * grupo, un local o una taquilla, incluidas sus entidades descendientes.
 */
final class UsuariosPorOperador
{
    /**
     * Entidades del subárbol alcanzado, agrupadas por tipo de operador.
     *
     * @param  array<int, int>  $ids
     * @return array<string, array<int, int>>
     */
    public static function entidades(string $tipo, array $ids): array
    {
        return match ($tipo) {
            'banca' => [
                'banca' => $ids,
                'grupo' => Grupo::query()->whereIn('banca_id', $ids)->pluck('id')->all(),
                'agencia' => Agencia::query()
                    ->whereHas('grupo', fn (Builder $g) => $g->whereIn('banca_id', $ids))
                    ->pluck('id')->all(),
                'taquilla' => Taquilla::query()
                    ->whereHas('grupo', fn (Builder $g) => $g->whereIn('banca_id', $ids))
                    ->pluck('id')->all(),
            ],
            'grupo' => [
                'grupo' => $ids,
                'agencia' => Agencia::query()->whereIn('grupo_id', $ids)->pluck('id')->all(),
                'taquilla' => Taquilla::query()->whereIn('grupo_id', $ids)->pluck('id')->all(),
            ],
            'agencia' => [
                'agencia' => $ids,
                'taquilla' => Taquilla::query()->whereIn('agencia_id', $ids)->pluck('id')->all(),
            ],
            default => ['taquilla' => $ids],
        };
    }

    /**
     * Acota una consulta de usuarios a los que operan alguna de las entidades
     * agrupadas por tipo.
     *
     * @param  array<string, array<int, int>>  $porTipo
     * @return Builder<User>
     */
    public static function restringiendo(Builder $query, array $porTipo): Builder
    {
        return $query->whereHas('operador', function (Builder $operador) use ($porTipo): void {
            $operador->where(function (Builder $sub) use ($porTipo): void {
                foreach ($porTipo as $tipo => $ids) {
                    $sub->orWhere(fn (Builder $coincide) => $coincide
                        ->where('entidad_tipo', $tipo)
                        ->whereIn('entidad_id', $ids));
                }
            });
        });
    }

    /**
     * Usuarios que operan una entidad del árbol o alguna de sus descendientes.
     *
     * @param  array<int, int>  $ids
     * @return Builder<User>
     */
    public static function deEntidad(string $tipo, array $ids): Builder
    {
        return self::restringiendo(User::query(), self::entidades($tipo, $ids));
    }
}
