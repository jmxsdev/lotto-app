<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PerfilEntidadRegistro extends Model
{
    protected $table = 'perfiles_entidad';

    protected $fillable = [
        'entidad_tipo',
        'entidad_id',
        'contacto',
        'fiscal',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'entidad_id' => 'integer',
        'contacto' => 'array',
        'fiscal' => 'array',
        'created_by' => 'integer',
        'updated_by' => 'integer',
    ];
}
