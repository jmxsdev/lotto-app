<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Registro del principal de sistema.
 *
 * Marca cuál usuario es el principal de sistema; la identidad (nombre, email,
 * credencial y rol `system_admin`) vive en `users`. No es una entidad del
 * árbol: no tiene operador, ni nivel, ni raíces.
 */
class SystemAdmin extends Model
{
    protected $fillable = [
        'user_id',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
