<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ContadorVenta extends Model
{
    protected $table = 'contadores_ventas';

    protected $fillable = [
        'entidad_tipo',
        'entidad_id',
        'juego_id',
        'moneda',
        'acumulado_centavos',
    ];

    protected $casts = [
        'entidad_id' => 'integer',
        'juego_id' => 'integer',
        'acumulado_centavos' => 'integer',
    ];
}
