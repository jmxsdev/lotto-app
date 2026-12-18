<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\QueryException;
use Lotto\Kernel\Identidad\Domain\Excepcion\EntidadYaTieneOperadorActivo;

class Operador extends Model
{
    /**
     * Índice único que impone un solo operador activo por entidad
     * (`entidad_tipo` + `entidad_activa_id`, la columna generada que vale
     * `entidad_id` solo cuando la fila está activa).
     */
    private const UNICO_DE_ENTIDAD_ACTIVA = 'operadores_entidad_tipo_entidad_activa_id_unique';

    protected $table = 'operadores';

    public $timestamps = false;

    protected $fillable = [
        'user_id',
        'entidad_tipo',
        'entidad_id',
        'active',
    ];

    protected $casts = [
        'active' => 'boolean',
    ];

    /**
     * Una entidad tiene como máximo un operador activo.
     *
     * El chequeo corre antes de escribir: quien intenta activar un segundo
     * operador para la misma entidad recibe la excepción de dominio, nunca el
     * error crudo del índice único. Es un rechazo, no un reemplazo: el
     * incumbente no se desactiva ni se toca.
     *
     * Entre el chequeo y la escritura hay una ventana: dos activaciones
     * concurrentes pueden ver ambas "sin operador activo" y la que llega
     * segunda choca contra el índice único. Ese choque también es este
     * rechazo, así que se traduce a la misma excepción de dominio; cualquier
     * otra violación (por ejemplo el único de `user_id`) sigue siendo el error
     * de base de datos que es. El índice único queda como última guarda para
     * los inserts que salteen el modelo.
     *
     * Vive en `save()` y no en un evento del modelo a propósito: el seeder de
     * artisan corre con los eventos apagados (`WithoutModelEvents`) y la regla
     * no puede dejar de valer por eso.
     *
     * @return bool
     */
    public function save(array $options = [])
    {
        $this->rechazarSegundoActivo();

        try {
            return parent::save($options);
        } catch (QueryException $excepcion) {
            if ($this->esViolacionDelUnicoDeEntidadActiva($excepcion)) {
                throw new EntidadYaTieneOperadorActivo(
                    (string) $this->entidad_tipo,
                    (int) $this->entidad_id,
                );
            }

            throw $excepcion;
        }
    }

    private function rechazarSegundoActivo(): void
    {
        // Sin `active` explícito, la columna usa su default de tabla: activo.
        if (! ($this->getAttribute('active') ?? true)) {
            return;
        }

        $yaHayOtroActivo = $this->newQuery()
            ->where('entidad_tipo', $this->entidad_tipo)
            ->where('entidad_id', $this->entidad_id)
            ->where('active', true)
            ->when($this->exists, fn ($query) => $query->where('id', '!=', $this->getKey()))
            ->exists();

        if ($yaHayOtroActivo) {
            throw new EntidadYaTieneOperadorActivo(
                (string) $this->entidad_tipo,
                (int) $this->entidad_id,
            );
        }
    }

    /**
     * Solo la violación del único de entidad activa se traduce: el resto de
     * los errores de base de datos (incluido el único de `user_id`) se
     * propagan tal cual.
     */
    private function esViolacionDelUnicoDeEntidadActiva(QueryException $excepcion): bool
    {
        $errorInfo = $excepcion->errorInfo ?? [];

        if (($errorInfo[0] ?? null) !== '23000' || (int) ($errorInfo[1] ?? 0) !== 1062) {
            return false;
        }

        return str_contains((string) ($errorInfo[2] ?? ''), self::UNICO_DE_ENTIDAD_ACTIVA);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function entidad(): MorphTo
    {
        return $this->morphTo(__FUNCTION__, 'entidad_tipo', 'entidad_id');
    }
}
