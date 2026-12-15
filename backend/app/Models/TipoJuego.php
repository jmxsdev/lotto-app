<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TipoJuego extends Model
{
    protected $table = 'tipos_juego';

    protected $fillable = [
        'codigo',
        'nombre',
        'activo',
        'limites_schema',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'activo' => 'boolean',
        'limites_schema' => 'array',
    ];

    public function juegos(): HasMany
    {
        return $this->hasMany(Juego::class, 'tipo_id');
    }
}
