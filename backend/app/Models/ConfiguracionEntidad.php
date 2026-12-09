<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ConfiguracionEntidad extends Model
{
    protected $table = 'configuraciones_entidad';

    protected $fillable = [
        'entidad_tipo',
        'entidad_id',
        'clave',
        'valor',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'entidad_id' => 'integer',
        'valor' => 'json',
        'created_by' => 'integer',
        'updated_by' => 'integer',
    ];
}
