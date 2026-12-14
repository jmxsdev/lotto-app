<?php

namespace App\Http\Controllers\Api;

use App\Audit\AuditAction;
use App\Audit\AuditEventData;
use App\Audit\AuditReason;
use App\Audit\AuditRecorder;
use App\Audit\AuditScopeResolver;
use App\Http\Controllers\Controller;
use App\Services\ClaveOperativaService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use InvalidArgumentException;
use Lotto\Kernel\ClaveOperativa\Domain\TipoClave;
use Lotto\Kernel\Participaciones\Domain\EntidadRef;

/**
 * Fachada self-service de la clave operativa (D-12).
 *
 * GET/PUT /api/v1/usuarios/clave-cierre operan sobre la clave de la entidad
 * del usuario autenticado (su operador activo), nunca sobre `users.clave_cierre`.
 * El re-cierre usa la clave propia de cada taquilla; para un operador de
 * taquilla esta fachada es la que configura esa clave.
 */
class ClaveCierreController extends Controller
{
    public function __construct(
        private readonly ClaveOperativaService $claves,
        private readonly AuditRecorder $recorder,
        private readonly AuditScopeResolver $scopeResolver,
    ) {}

    /**
     * Estado self-service de la clave de la entidad del usuario autenticado.
     */
    public function show(Request $request): JsonResponse
    {
        [$entidad] = $this->entidadDelUsuario($request);

        $estado = $this->claves->estado($entidad, TipoClave::CierreCaja, $request->user());

        return response()->json([
            'clave_configurada' => $estado['configurada'],
        ]);
    }

    /**
     * Configura o cambia la clave de la entidad del usuario autenticado.
     *
     * La mutación y el evento `clave_operativa.updated` comparten transacción:
     * si la evidencia no se persiste, la clave tampoco cambia. El evento nunca
     * registra la clave, su hash ni los campos `clave_actual`/`clave_nueva`.
     */
    public function update(Request $request): JsonResponse
    {
        $user = $request->user();
        [$entidad, $modelo] = $this->entidadDelUsuario($request);

        $rules = [
            'clave_nueva' => 'required|digits_between:4,8',
            'clave_actual' => 'nullable|digits_between:4,8',
            'reason_code' => ['required', Rule::enum(AuditReason::class)],
            'reason_text' => 'nullable|string|max:500',
        ];

        $tieneClave = $this->claves->efectiva($entidad, TipoClave::CierreCaja) !== null;

        if ($tieneClave) {
            $rules['clave_actual'] = 'required|digits_between:4,8';
        }

        $validated = $request->validate($rules);

        $antes = $this->claves->estado($entidad, TipoClave::CierreCaja, $user);
        $reason = AuditReason::from((string) $validated['reason_code']);
        $reasonText = $validated['reason_text'] ?? null;

        try {
            DB::transaction(function () use ($validated, $user, $entidad, $modelo, $antes, $reason, $reasonText): void {
                $despues = $this->claves->configurar(
                    $entidad,
                    TipoClave::CierreCaja,
                    (string) $validated['clave_nueva'],
                    $validated['clave_actual'] ?? null,
                    $user,
                );

                $event = (new AuditEventData(
                    action: AuditAction::ClaveOperativaUpdated,
                    entityType: 'clave_operativa',
                    entityId: $entidad->id,
                    scope: $this->scopeResolver->forModel($modelo),
                    before: $antes,
                    after: $despues,
                ))->withReason($reason, $reasonText);

                $this->recorder->critical(AuditAction::ClaveOperativaUpdated, $event);
            });
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['clave_configurada' => true]);
    }

    /**
     * Entidad del operador activo del usuario autenticado.
     *
     * @return array{0: EntidadRef, 1: Model}
     */
    private function entidadDelUsuario(Request $request): array
    {
        $operador = $request->user()->operador;

        if ($operador === null) {
            abort(422, 'El usuario no tiene una entidad asociada.');
        }

        if ((string) $operador->entidad_tipo === 'taquilla') {
            abort(403, 'La taquilla usa la clave de su entidad superior; no configura clave.');
        }

        $modelo = $operador->entidad;

        if ($modelo === null) {
            abort(422, 'La entidad del usuario no existe.');
        }

        return [
            new EntidadRef((string) $operador->entidad_tipo, (int) $operador->entidad_id),
            $modelo,
        ];
    }
}
