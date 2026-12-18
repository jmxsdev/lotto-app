<?php

namespace App\Models;

use App\Support\Scope\AmbitoDeUsuario;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Collection;
use Laravel\Sanctum\HasApiTokens;
use Lotto\Kernel\Identidad\Domain\Rol;
use Spatie\Permission\Traits\HasRoles;

class User extends Authenticatable
{
    use HasApiTokens, HasFactory, HasRoles, Notifiable;

    /**
     * Atributos calculados (no persistidos) que conservan el contrato de
     * API/panel: `role` sale siempre de Spatie y los identificadores de
     * banca, grupo, agencia y taquilla salen del operador activo del usuario.
     *
     * @var array<int, string>
     */
    protected $appends = ['role', 'banca_id', 'grupo_id', 'agencia_id', 'taquilla_id'];

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'created_by',
        'name',
        'email',
        'password',
        'active',
        'clave_cierre',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var array<int, string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        'clave_cierre',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'email_verified_at' => 'datetime',
        'active' => 'boolean',
    ];

    public function guardName()
    {
        return 'api';
    }

    /**
     * Rol único efectivo del usuario. Fuente única: Spatie (`getRoleNames()`);
     * nunca la columna legacy `users.role`.
     *
     * Prioridad fija `super_master > master > banca > grupo > agencia >
     * taquilla`; para roles fuera de catálogo, el primero en orden alfabético.
     * Sin roles: `null` (fail-closed).
     */
    public function primaryRole(): ?string
    {
        $names = $this->getRoleNames();

        foreach (Rol::cases() as $rol) {
            if ($names->contains($rol->value)) {
                return $rol->value;
            }
        }

        return $names->sort()->first();
    }

    /**
     * Accessor del atributo calculado `role` (compatibilidad de API/panel).
     */
    public function getRoleAttribute(): ?string
    {
        return $this->primaryRole();
    }

    /**
     * Ámbito de negocio del usuario: única fuente de sus identificadores de
     * banca, grupo, agencia y taquilla. Sale del operador activo y de la
     * cadena de ancestros de la entidad que opera; sin operador no hay ámbito.
     */
    public function ambito(): AmbitoDeUsuario
    {
        return AmbitoDeUsuario::desdeOperador($this);
    }

    public function getBancaIdAttribute(): ?int
    {
        return $this->ambito()->bancaId();
    }

    public function getGrupoIdAttribute(): ?int
    {
        return $this->ambito()->grupoId();
    }

    public function getAgenciaIdAttribute(): ?int
    {
        return $this->ambito()->agenciaId();
    }

    public function getTaquillaIdAttribute(): ?int
    {
        return $this->ambito()->taquillaId();
    }

    // Relaciones
    /**
     * Bancas que este usuario administra como super banca (master).
     *
     * El vínculo vive en `bancas.master_id`, que apunta a `masters.id`.
     * Se resuelve a través del operador activo para que la relación funcione
     * con eager loading, `whereHas` y `withCount` sin depender de un accessor
     * como clave local.
     */
    public function bancas(): HasManyThrough
    {
        return $this->hasManyThrough(
            Banca::class,
            Operador::class,
            'user_id',
            'master_id',
            'id',
            'entidad_id',
        )
            ->where('operadores.entidad_tipo', 'master')
            ->where('operadores.active', true);
    }

    public function operador(): HasOne
    {
        return $this->hasOne(Operador::class)->where('active', true);
    }

    public function getMasterEntityIdAttribute(): ?int
    {
        $entidad = $this->operador?->entidad;

        return $entidad instanceof Master ? $entidad->id : null;
    }

    /**
     * Usuario que creó esta fila (metadata; puede ser null en preexistentes).
     */
    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Usuarios creados por este usuario (metadata de fila).
     */
    public function createdUsers()
    {
        return $this->hasMany(User::class, 'created_by');
    }

    public function logs()
    {
        return $this->hasMany(Log::class);
    }

    public function exchangeRates()
    {
        return $this->hasMany(ExchangeRate::class, 'set_by');
    }

    public function pagosAutorizados()
    {
        return $this->hasMany(Pago::class, 'created_by');
    }

    public function cierresCaja()
    {
        return $this->hasMany(CierreCaja::class, 'created_by');
    }

    /**
     * IDs de las bancas cuyo master es este usuario (super banca).
     *
     * @return Collection<int, int>
     */
    public function masterBancaIds(): Collection
    {
        return $this->bancas()->pluck('bancas.id');
    }

    /**
     * Closure de alcance master para queries con columna directa de banca
     * (Grupo, Taquilla, User, JuegoLimite → 'banca_id'; Banca → 'id').
     *
     * Lista vacía ⇒ whereRaw('1=0'): el master sin bancas ve NADA, nunca global.
     */
    public function masterBancaScope(string $column = 'banca_id'): \Closure
    {
        $ids = $this->masterBancaIds();

        if ($ids->isEmpty()) {
            return fn ($query) => $query->whereRaw('1=0');
        }

        return fn ($query) => $query->whereIn($column, $ids);
    }

    /**
     * Closure de alcance master para queries que cuelgan de taquillas
     * (Apuesta, Ticket, CierreCaja): acota por la cadena taquilla→grupo→banca.
     *
     * Lista vacía ⇒ whereRaw('1=0'): el master sin bancas ve NADA, nunca global.
     */
    public function masterBancaChainScope(): \Closure
    {
        $ids = $this->masterBancaIds();

        if ($ids->isEmpty()) {
            return fn ($query) => $query->whereRaw('1=0');
        }

        return fn ($query) => $query->whereHas('taquilla.grupo.banca', fn ($b) => $b->whereIn('banca_id', $ids));
    }

    /**
     * Closure de alcance master para queries cuyo primer eslabón es el grupo
     * (Taquilla): acota por la cadena grupo→banca.
     *
     * Lista vacía ⇒ whereRaw('1=0'): el master sin bancas ve NADA, nunca global.
     */
    public function masterBancaGroupScope(string $relation = 'grupo'): \Closure
    {
        $ids = $this->masterBancaIds();

        if ($ids->isEmpty()) {
            return fn ($query) => $query->whereRaw('1=0');
        }

        return fn ($query) => $query->whereHas($relation, fn ($g) => $g->whereIn('banca_id', $ids));
    }

    /**
     * ¿Este usuario (rol master) administra la banca indicada?
     */
    public function masterCanAccessBanca(int $bancaId): bool
    {
        return $this->masterBancaIds()->contains($bancaId);
    }
}
