<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * La marca de desactivación por ancestro (`desactivado_por_tipo`,
 * `desactivado_por_id`) no es fillable: solo la escribe el flujo de toggle
 * mediante `MarcaDesactivacionAncestroService`.
 */
class Agencia extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'name', 'code', 'grupo_id', 'active', 'created_by',
        'rif', 'email', 'telefono', 'direccion', 'estado', 'municipio',
    ];

    protected $casts = [
        'active' => 'boolean',
        'desactivado_por_id' => 'integer',
    ];

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function grupo()
    {
        return $this->belongsTo(Grupo::class);
    }

    public function taquillas()
    {
        return $this->hasMany(Taquilla::class);
    }

    public function users()
    {
        return $this->hasMany(User::class);
    }

    public function juegoLimites()
    {
        return $this->hasMany(JuegoLimite::class, 'entidad_id')
            ->where('entidad_tipo', 'agencia');
    }

    public function operador(): MorphOne
    {
        return $this->morphOne(Operador::class, 'entidad', 'entidad_tipo', 'entidad_id')
            ->where('active', true);
    }
}
