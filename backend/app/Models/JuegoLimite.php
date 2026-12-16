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
 * niveles de la jerarquía. Los atributos `banca_id`, `grupo_id` y
 * `taquilla_id` se derivan de la cadena para mantener compatibilidad con
 * consumidores legacy; no son columnas.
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

    protected $appends = [
        'banca_id',
        'grupo_id',
        'taquilla_id',
    ];

    /** @var array<string, int>|null */
    private ?array $cadenaCache = null;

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

    public function getBancaIdAttribute(): ?int
    {
        return $this->cadena()['banca'] ?? null;
    }

    public function getGrupoIdAttribute(): ?int
    {
        return $this->cadena()['grupo'] ?? null;
    }

    public function getTaquillaIdAttribute(): ?int
    {
        return $this->cadena()['taquilla'] ?? null;
    }

    public function getAgenciaIdAttribute(): ?int
    {
        return $this->cadena()['agencia'] ?? null;
    }

    public function getMasterIdAttribute(): ?int
    {
        return $this->cadena()['master'] ?? null;
    }

    public function getSuperMasterIdAttribute(): ?int
    {
        return $this->cadena()['super_master'] ?? null;
    }

    /**
     * Cadena completa de la entidad dueña, de nivel específico a raíz.
     *
     * @return array<string, int>
     */
    public function cadena(): array
    {
        if ($this->cadenaCache !== null) {
            return $this->cadenaCache;
        }

        $cadena = [];
        $modelo = $this->entidad;

        for ($i = 0; $i < 6 && $modelo !== null; $i++) {
            $tipo = match (true) {
                $modelo instanceof SuperMaster => 'super_master',
                $modelo instanceof Master => 'master',
                $modelo instanceof Banca => 'banca',
                $modelo instanceof Grupo => 'grupo',
                $modelo instanceof Agencia => 'agencia',
                $modelo instanceof Taquilla => 'taquilla',
                default => null,
            };

            if ($tipo === null || isset($cadena[$tipo])) {
                break;
            }

            $cadena[$tipo] = (int) $modelo->getKey();

            $modelo = match (true) {
                $modelo instanceof Master => $modelo->superMaster,
                $modelo instanceof Banca => $modelo->master,
                $modelo instanceof Grupo => $modelo->banca,
                $modelo instanceof Agencia => $modelo->grupo,
                $modelo instanceof Taquilla => $modelo->agencia ?? $modelo->grupo,
                default => null,
            };
        }

        return $this->cadenaCache = $cadena;
    }
}
