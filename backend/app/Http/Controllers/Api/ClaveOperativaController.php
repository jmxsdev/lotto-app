<?php

namespace App\Http\Controllers\Api;

use App\Audit\AuditAction;
use App\Audit\AuditEventData;
use App\Audit\AuditReason;
use App\Audit\AuditRecorder;
use App\Audit\AuditScopeResolver;
use App\Exceptions\ClaveOperativaBloqueadaException;
use App\Http\Controllers\Controller;
use App\Services\ClaveOperativaService;
use App\Services\ParticipacionService;
use App\Support\Scope\AlcanceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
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
        private readonly AuditRecorder $recorder,
        private readonly AuditScopeResolver $scopeResolver,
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
            'reason_code' => ['required', Rule::enum(AuditReason::class)],
            'reason_text' => 'nullable|string|max:500',
        ]);

        $tipo = $this->tipoClave($request);
        $antes = $this->claves->estado($entidad, $tipo, $request->user());
        $reason = AuditReason::from((string) $validated['reason_code']);
        $reasonText = $validated['reason_text'] ?? null;

        try {
            $estado = DB::transaction(function () use ($request, $entidad, $tipo, $validated, $antes, $reason, $reasonText): array {
                $estado = $this->claves->configurar(
                    $entidad,
                    $tipo,
                    (string) $validated['clave_nueva'],
                    $validated['clave_actual'] ?? null,
                    $request->user(),
                );

                $this->auditar(
                    AuditAction::ClaveOperativaUpdated,
                    $entidad,
                    $antes,
                    $estado,
                    $reason,
                    $reasonText,
                );

                return $estado;
            });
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

        $tipo = $this->tipoClave($request);

        try {
            // `validar()` persiste intentos/lockout en autocommit: si la
            // auditoría del fallo falla, el intento igual queda registrado.
            $resultado = $this->claves->validar(
                $entidad,
                $tipo,
                (string) $validated['clave'],
                $request->user(),
            );
        } catch (ClaveOperativaBloqueadaException $e) {
            DB::transaction(function () use ($entidad, $e): void {
                $this->auditarValidacion($entidad, AuditAction::ClaveOperativaBlocked, [
                    'motivo' => 'lockout',
                    'bloqueada_hasta' => $e->bloqueadaHasta->format('c'),
                ]);
            });

            return response()->json([
                'message' => 'La clave operativa está bloqueada temporalmente.',
                'bloqueada_hasta' => $e->bloqueadaHasta->format('c'),
            ], 423);
        } catch (RuntimeException $e) {
            DB::transaction(function () use ($entidad): void {
                $this->auditarValidacion($entidad, AuditAction::ClaveOperativaValidationFailed, [
                    'motivo' => 'clave_incorrecta',
                ]);
            });

            return response()->json(['message' => $e->getMessage()], 422);
        }

        DB::transaction(function () use ($entidad): void {
            $this->auditarValidacion($entidad, AuditAction::ClaveOperativaValidated, ['valida' => true]);
        });

        return response()->json($resultado);
    }

    public function reset(Request $request, string $tipo, int $id): JsonResponse
    {
        $entidad = $this->entidad($tipo, $id);
        $this->autorizarGestion($request, $entidad);

        $validated = $request->validate([
            'reason_code' => ['required', Rule::enum(AuditReason::class)],
            'reason_text' => 'nullable|string|max:500',
        ]);

        $tipoClave = $this->tipoClave($request);
        $antes = $this->claves->estado($entidad, $tipoClave, $request->user());

        $estado = DB::transaction(function () use ($request, $entidad, $tipoClave, $antes, $validated): array {
            $estado = $this->claves->reset($entidad, $tipoClave, $request->user());

            $this->auditar(
                AuditAction::ClaveOperativaReset,
                $entidad,
                $antes,
                $estado,
                AuditReason::from((string) $validated['reason_code']),
                $validated['reason_text'] ?? null,
            );

            return $estado;
        });

        return response()->json($estado);
    }

    public function desactivar(Request $request, string $tipo, int $id): JsonResponse
    {
        $entidad = $this->entidad($tipo, $id);
        $this->autorizarGestion($request, $entidad);

        $validated = $request->validate([
            'reason_code' => ['required', Rule::enum(AuditReason::class)],
            'reason_text' => 'nullable|string|max:500',
        ]);

        $tipoClave = $this->tipoClave($request);
        $antes = $this->claves->estado($entidad, $tipoClave, $request->user());

        $estado = DB::transaction(function () use ($request, $entidad, $tipoClave, $antes, $validated): array {
            $estado = $this->claves->desactivar($entidad, $tipoClave, $request->user());

            $this->auditar(
                AuditAction::ClaveOperativaDeactivated,
                $entidad,
                $antes,
                $estado,
                AuditReason::from((string) $validated['reason_code']),
                $validated['reason_text'] ?? null,
            );

            return $estado;
        });

        return response()->json($estado);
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
        if ($this->esPropia($request, $entidad)) {
            return;
        }

        $modelo = $this->entidades->entidad($entidad);

        if ($modelo === null || ! $this->alcance->alcanceDeEntidad($request->user(), $entidad->tipo, $modelo)) {
            abort(403, 'No tienes acceso a la clave de esta entidad.');
        }
    }

    private function autorizarGestion(Request $request, EntidadRef $entidad): void
    {
        // La taquilla no tiene clave propia: el cierre usa la clave de un
        // ancestro del mismo árbol.
        if ($entidad->tipo === 'taquilla') {
            abort(422, 'La clave de cierre pertenece a una entidad superior; la taquilla no gestiona clave.');
        }

        // Cada entidad gestiona únicamente su propia clave.
        if (! $this->esPropia($request, $entidad)) {
            abort(403, 'No tienes permiso para gestionar la clave de esta entidad.');
        }
    }

    /**
     * ¿La entidad objetivo es la entidad del operador activo del actor?
     */
    private function esPropia(Request $request, EntidadRef $entidad): bool
    {
        $operador = $request->user()->operador;

        return $operador !== null
            && (string) $operador->entidad_tipo === $entidad->tipo
            && (int) $operador->entidad_id === (int) $entidad->id;
    }

    /**
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     */
    private function auditar(
        AuditAction $action,
        EntidadRef $entidad,
        array $before,
        array $after,
        AuditReason $reason,
        ?string $reasonText,
    ): void {
        $modelo = $this->entidades->entidad($entidad);

        $event = (new AuditEventData(
            action: $action,
            entityType: 'clave_operativa',
            entityId: $entidad->id,
            scope: $this->scopeResolver->forModel($modelo),
            before: $before,
            after: $after,
        ))->withReason($reason, $reasonText);

        $this->recorder->critical($action, $event);
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function auditarValidacion(EntidadRef $entidad, AuditAction $action, array $context): void
    {
        $modelo = $this->entidades->entidad($entidad);

        // S6: la evidencia de validación de clave es fail-closed (diseño
        // clave-operativa): si la auditoría no se puede escribir, la
        // validación no devuelve un resultado válido.
        $this->recorder->critical($action, new AuditEventData(
            action: $action,
            entityType: 'clave_operativa',
            entityId: $entidad->id,
            scope: $this->scopeResolver->forModel($modelo),
            context: $context,
        ));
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
