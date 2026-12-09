<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ClaveOperativa extends Model
{
    protected $table = 'claves_operativas';

    protected $fillable = [
        'entidad_tipo',
        'entidad_id',
        'tipo',
        'hash',
        'activa',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'entidad_id' => 'integer',
        'activa' => 'boolean',
        'created_by' => 'integer',
        'updated_by' => 'integer',
    ];

    protected $hidden = ['hash'];
}
