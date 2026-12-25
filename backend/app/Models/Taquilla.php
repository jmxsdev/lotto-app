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
class Taquilla extends Model
{
    use ExponePerfilYConfiguracionDeEntidad, HasFactory, SoftDeletes;

    public const TIPO_ENTIDAD = 'taquilla';

    protected $fillable = [
        'name', 'code', 'grupo_id', 'agencia_id', 'mac_address', 'device_fingerprint', 'activation_code',
        'active', 'last_connection_at', 'created_by',
    ];

    protected $casts = [
        'active' => 'boolean',
        'last_connection_at' => 'datetime',
        'desactivado_por_id' => 'integer',
    ];

    protected $hidden = ['perfilEntidad', 'configuracionesEntidad'];

    protected $appends = [
        'rif', 'email', 'telefono', 'direccion', 'estado', 'municipio',
        'vigencia_premios', 'tiempo_eliminacion',
    ];

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function grupo()
    {
        return $this->belongsTo(Grupo::class);
    }

    public function agencia()
    {
        return $this->belongsTo(Agencia::class);
    }

    public function operador(): MorphOne
    {
        return $this->morphOne(Operador::class, 'entidad', 'entidad_tipo', 'entidad_id')
            ->where('active', true);
    }

    public function apuestas()
    {
        return $this->hasMany(Apuesta::class);
    }

    public function pagos()
    {
        return $this->hasMany(Pago::class);
    }

    public function cierresCaja()
    {
        return $this->hasMany(CierreCaja::class);
    }

    public function juegoLimites()
    {
        return $this->hasMany(JuegoLimite::class, 'entidad_id')
            ->where('entidad_tipo', 'taquilla');
    }
}
