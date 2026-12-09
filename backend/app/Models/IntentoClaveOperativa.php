<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class IntentoClaveOperativa extends Model
{
    protected $table = 'intentos_clave_operativa';

    protected $fillable = [
        'user_id',
        'entidad_tipo',
        'entidad_id',
        'tipo',
        'intentos_fallidos',
        'bloqueada_hasta',
    ];

    protected $casts = [
        'user_id' => 'integer',
        'entidad_id' => 'integer',
        'intentos_fallidos' => 'integer',
        'bloqueada_hasta' => 'datetime',
    ];
}
