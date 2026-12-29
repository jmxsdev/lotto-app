<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * Límite de juego por entidad y moneda.
 *
 * La entidad es genérica (`entidad_tipo` + `entidad_id`) y cubre los seis
 * niveles de la jerarquía. No hay columnas ni accessors de nivel simulados:
 * la cadena de una entidad la resuelve `ArbolEntidadesService`.
 */
class JuegoLimite extends Model
{
    use HasFactory;

    /** Niveles válidos de la jerarquía. */
    public const TIPOS = [
        'super_master',
        'master',
        'banca',
        'grupo',
        'agencia',
        'taquilla',
    ];

    protected $fillable = [
        'juego_id',
        'entidad_tipo',
        'entidad_id',
        'moneda',
        'limite_minimo',
        'limite_maximo',
        'limite_tiempo',
    ];

    protected $casts = [
        'juego_id' => 'integer',
        'entidad_id' => 'integer',
        'limite_minimo' => 'decimal:2',
        'limite_maximo' => 'decimal:2',
        'limite_tiempo' => 'integer',
    ];

    protected $hidden = [
        'fraccion',
        'entidad',
    ];

    public function juego(): BelongsTo
    {
        return $this->belongsTo(Juego::class);
    }

    /**
     * Entidad dueña del límite, resuelta por el morph map global.
     */
    public function entidad(): MorphTo
    {
        return $this->morphTo('entidad', 'entidad_tipo', 'entidad_id');
    }

    /**
     * Solo filas cuyo juego está activo: los límites de juegos inactivos
     * (p. ej. la-ricachona, REQ7) no deben exponerse en la matriz de límites.
     */
    public function scopeDeJuegosActivos(Builder $query): Builder
    {
        return $query->whereHas('juego', fn (Builder $q) => $q->where('active', true));
    }

    public function scopeParaEntidad(Builder $query, string $tipo, int $id): Builder
    {
        return $query->where('entidad_tipo', $tipo)->where('entidad_id', $id);
    }
}
