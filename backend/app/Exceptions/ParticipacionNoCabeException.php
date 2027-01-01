<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * Movimiento de entidad rechazado porque la participación vigente del hijo
 * no cabe en el disponible del nuevo padre (diseño participaciones §C).
 */
final class ParticipacionNoCabeException extends RuntimeException
{
    /**
     * @param  array<int, array<string, mixed>>  $ajustes
     */
    public function __construct(
        public readonly int $maximoPermitidoBps,
        public readonly array $ajustes,
        string $message = 'La participación actual no cabe en el disponible del nuevo padre.',
    ) {
        parent::__construct($message);
    }

    public function render(Request $request): JsonResponse
    {
        return response()->json([
            'message' => $this->getMessage(),
            'maximo_permitido_bps' => $this->maximoPermitidoBps,
            'ajustes' => $this->ajustes,
        ], 422);
    }
}
