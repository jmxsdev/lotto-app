<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Participacion extends Model
{
    protected $table = 'participaciones';

    protected $fillable = [
        'padre_tipo',
        'padre_id',
        'hijo_tipo',
        'hijo_id',
        'juego_id',
        'porcentaje_bps',
        'porcentaje_anterior_bps',
        'reason_code',
        'reason_text',
        'vigente_desde',
        'vigente_hasta',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'padre_id' => 'integer',
        'hijo_id' => 'integer',
        'juego_id' => 'integer',
        'porcentaje_bps' => 'integer',
        'porcentaje_anterior_bps' => 'integer',
        'vigente_desde' => 'datetime',
        'vigente_hasta' => 'datetime',
        'created_by' => 'integer',
        'updated_by' => 'integer',
    ];
}
