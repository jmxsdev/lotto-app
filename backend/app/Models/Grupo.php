<?php

namespace App\Models;

use App\Models\Concerns\ExponePerfilYConfiguracionDeEntidad;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * La marca de desactivación por ancestro (`desactivado_por_tipo`,
 * `desactivado_por_id`) no es fillable: solo la escribe el flujo de toggle
 * mediante `MarcaDesactivacionAncestroService`.
 */
class Grupo extends Model
{
    use ExponePerfilYConfiguracionDeEntidad, HasFactory, SoftDeletes;

    public const TIPO_ENTIDAD = 'grupo';

    protected $fillable = [
        'name', 'code', 'banca_id', 'active', 'created_by',
    ];

    protected $casts = [
        'active' => 'boolean',
        'desactivado_por_id' => 'integer',
    ];

    protected $hidden = ['perfilEntidad', 'configuracionesEntidad'];

    protected $appends = [
        'rif', 'email', 'telefono', 'direccion', 'estado', 'municipio',
        'monedas_permitidas', 'vigencia_premios', 'tiempo_eliminacion',
    ];

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function banca()
    {
        return $this->belongsTo(Banca::class);
    }

    public function taquillas()
    {
        return $this->hasMany(Taquilla::class);
    }

    public function agencias()
    {
        return $this->hasMany(Agencia::class);
    }

    public function operador(): MorphOne
    {
        return $this->morphOne(Operador::class, 'entidad', 'entidad_tipo', 'entidad_id')
            ->where('active', true);
    }

    public function juegoLimites()
    {
        return $this->hasMany(JuegoLimite::class, 'entidad_id')
            ->where('entidad_tipo', 'grupo');
    }
}
