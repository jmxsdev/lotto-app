<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\ClaveOperativaBloqueadaException;
use App\Http\Controllers\Controller;
use App\Services\ClaveOperativaService;
use App\Services\ParticipacionService;
use App\Support\Scope\AlcanceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Lotto\Kernel\ClaveOperativa\Domain\TipoClave;
use Lotto\Kernel\Participaciones\Domain\EntidadRef;
use RuntimeException;

/**
 * Clave operativa por entidad (D-12).
 *
 * GET/PUT sobre la propia entidad; validar desde cualquier operador del
 * árbol; reset por la entidad o un ancestro con gestión. El hash nunca se
 * serializa. La integración con el re-cierre usa esta API en F4.
 */
final class ClaveOperativaController extends Controller
{
    public function __construct(
        private readonly ClaveOperativaService $claves,
        private readonly ParticipacionService $entidades,
        private readonly AlcanceService $alcance,
    ) {}

    public function show(Request $request, string $tipo, int $id): JsonResponse
    {
        $entidad = $this->entidad($tipo, $id);
        $this->autorizarLectura($request, $entidad);

        return response()->json($this->claves->estado(
            $entidad,
            $this->tipoClave($request),
            $request->user(),
        ));
    }

    public function update(Request $request, string $tipo, int $id): JsonResponse
    {
        $entidad = $this->entidad($tipo, $id);
        $this->autorizarGestion($request, $entidad);

        $validated = $request->validate([
            'clave_nueva' => 'required|string',
            'clave_actual' => 'nullable|string',
            'reason_code' => 'nullable|string|max:64',
            'reason_text' => 'nullable|string|max:500',
        ]);

        try {
            $estado = $this->claves->configurar(
                $entidad,
                $this->tipoClave($request),
                (string) $validated['clave_nueva'],
                $validated['clave_actual'] ?? null,
                $request->user(),
            );
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json($estado);
    }

    public function validar(Request $request, string $tipo, int $id): JsonResponse
    {
        $entidad = $this->entidad($tipo, $id);
        $this->autorizarLectura($request, $entidad);

        $validated = $request->validate([
            'clave' => 'required|string',
        ]);

        try {
            return response()->json($this->claves->validar(
                $entidad,
                $this->tipoClave($request),
                (string) $validated['clave'],
                $request->user(),
            ));
        } catch (ClaveOperativaBloqueadaException $e) {
            return response()->json([
                'message' => 'La clave operativa está bloqueada temporalmente.',
                'bloqueada_hasta' => $e->bloqueadaHasta->format('c'),
            ], 423);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function reset(Request $request, string $tipo, int $id): JsonResponse
    {
        $entidad = $this->entidad($tipo, $id);
        $this->autorizarGestion($request, $entidad);

        return response()->json($this->claves->reset(
            $entidad,
            $this->tipoClave($request),
            $request->user(),
        ));
    }

    public function desactivar(Request $request, string $tipo, int $id): JsonResponse
    {
        $entidad = $this->entidad($tipo, $id);
        $this->autorizarGestion($request, $entidad);

        return response()->json($this->claves->desactivar(
            $entidad,
            $this->tipoClave($request),
            $request->user(),
        ));
    }

    private function entidad(string $tipo, int $id): EntidadRef
    {
        $ref = new EntidadRef($tipo, $id);
        $modelo = $this->entidades->entidad($ref);

        if ($modelo === null) {
            abort(404, 'Tipo de entidad no soportado.');
        }

        return $ref;
    }

    private function autorizarLectura(Request $request, EntidadRef $entidad): void
    {
        $modelo = $this->entidades->entidad($entidad);

        if ($modelo === null || ! $this->alcance->alcanceDeEntidad($request->user(), $entidad->tipo, $modelo)) {
            abort(403, 'No tienes acceso a la clave de esta entidad.');
        }
    }

    private function autorizarGestion(Request $request, EntidadRef $entidad): void
    {
        $modelo = $this->entidades->entidad($entidad);

        if ($modelo === null || ! $this->alcance->puedeGestionar($request->user(), $entidad->tipo, $modelo)) {
            abort(403, 'No tienes permiso para gestionar la clave de esta entidad.');
        }
    }

    private function tipoClave(Request $request): TipoClave
    {
        $tipo = (string) ($request->query('tipo') ?? $request->input('tipo') ?? TipoClave::CierreCaja->value);
        $enum = TipoClave::tryFrom($tipo);

        if ($enum === null) {
            abort(422, 'Tipo de clave no soportado.');
        }

        return $enum;
    }
}
