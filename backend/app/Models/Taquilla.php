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

    /**
     * Invariante de negocio: toda taquilla nace con un local (agencia)
     * coherente con su grupo. Si el alta no trae agencia_id, se le asigna
     * (o crea) el local del grupo; la columna además es NOT NULL en la
     * base, así que ni por fuera del modelo puede existir una taquilla
     * sin local.
     */
    protected static function booted(): void
    {
        static::creating(function (Taquilla $taquilla): void {
            if ($taquilla->agencia_id === null && $taquilla->grupo_id !== null) {
                $taquilla->agencia_id = Agencia::firstOrCreate(
                    ['grupo_id' => $taquilla->grupo_id],
                    [
                        'name' => 'Local asignado automáticamente',
                        'code' => 'AG-'.strtoupper(uniqid()),
                        'active' => true,
                    ],
                )->id;
            }
        });
    }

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
