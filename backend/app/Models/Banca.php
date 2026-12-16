<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Database\Eloquent\SoftDeletes;

class Banca extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'name', 'code', 'config', 'monedas_permitidas', 'vigencia_premios', 'tiempo_eliminacion', 'active', 'created_by', 'master_id',
        'rif', 'email', 'telefono', 'direccion', 'estado', 'municipio',
    ];

    protected $casts = [
        'config' => 'array',
        'monedas_permitidas' => 'array',
        'vigencia_premios' => 'integer',
        'tiempo_eliminacion' => 'integer',
        'active' => 'boolean',
    ];

    protected $hidden = ['laravel_through_key'];

    // Relaciones
    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function master(): BelongsTo
    {
        return $this->belongsTo(Master::class, 'master_id');
    }

    public function grupos()
    {
        return $this->hasMany(Grupo::class);
    }

    public function configuraciones()
    {
        return $this->hasMany(Configuracion::class);
    }

    public function users()
    {
        return $this->hasMany(User::class);
    }

    public function operador(): MorphOne
    {
        return $this->morphOne(Operador::class, 'entidad', 'entidad_tipo', 'entidad_id')
            ->where('active', true);
    }

    public function juegoLimites()
    {
        return $this->hasMany(JuegoLimite::class, 'entidad_id')
            ->where('entidad_tipo', 'banca');
    }
}
