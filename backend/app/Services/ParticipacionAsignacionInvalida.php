<?php

namespace App\Services;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

/**
 * Asignación de participación rechazada.
 *
 * Lleva el detalle accionable del diseño: `maximo_permitido_bps` cuando la
 * suma cero del padre no deja lugar, o la lista `hijos_afectados` cuando el
 * nuevo porcentaje queda por debajo de lo que el hijo ya reparte.
 */
final class ParticipacionAsignacionInvalida extends InvalidArgumentException
{
    /**
     * @param  array<int, array<string, mixed>>  $hijosAfectados
     */
    public function __construct(
        string $message,
        public readonly ?int $maximoPermitidoBps = null,
        public readonly array $hijosAfectados = [],
    ) {
        parent::__construct($message);
    }

    public function render(Request $request): JsonResponse
    {
        return response()->json([
            'message' => $this->getMessage(),
            'maximo_permitido_bps' => $this->maximoPermitidoBps,
            'hijos_afectados' => $this->hijosAfectados,
        ], 422);
    }
}
