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
class Agencia extends Model
{
    use ExponePerfilYConfiguracionDeEntidad, HasFactory, SoftDeletes;

    public const TIPO_ENTIDAD = 'agencia';

    protected $fillable = [
        'name', 'code', 'grupo_id', 'active', 'created_by',
    ];

    protected $casts = [
        'active' => 'boolean',
        'desactivado_por_id' => 'integer',
    ];

    protected $hidden = ['perfilEntidad', 'configuracionesEntidad'];

    protected $appends = [
        'rif', 'email', 'telefono', 'direccion', 'estado', 'municipio',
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
