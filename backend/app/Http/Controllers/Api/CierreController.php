<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\AuditValidationException;
use App\Exceptions\AuditWriteException;
use App\Exceptions\ClaveCierreInvalidaException;
use App\Http\Controllers\Controller;
use App\Models\CierreCaja;
use App\Models\Taquilla;
use App\Services\CierreService;
use App\Support\Scope\AlcanceService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class CierreController extends Controller
{
    private CierreService $cierreService;

    public function __construct(
        CierreService $cierreService,
        private readonly AlcanceService $alcance
    ) {
        $this->cierreService = $cierreService;
    }

    /**
     * Ejecutar un cierre de caja manual de una taquilla (máquina).
     *
     * La taquilla (rol taquilla) cierra su propia caja; los roles
     * administrativos deben indicar la taquilla (taquilla_id) dentro de
     * su alcance jerárquico.
     *
     * Cada POST crea SIEMPRE una fila nueva encadenada (201, reclosed=false),
     * aunque ya existan cierres en el día. No se exige clave ni motivo: el
     * PIN queda para corregir un cierre ya emitido (`corregir`). Si un cliente
     * viejo envía `clave_cierre`/`reason_*`, se ignoran sin validarse ni
     * auditarse.
     */
    public function store(Request $request)
    {
        $user = $request->user();

        $validated = $request->validate([
            'arqueo_efectivo_bs' => 'nullable|numeric|min:0',
            'arqueo_efectivo_usd' => 'nullable|numeric|min:0',
        ]);

        $taquillaId = $this->resolveTaquillaParaCierre($user, $request);

        try {
            $resultado = $this->cierreService->crearCierre(
                $taquillaId,
                $user->id,
                isset($validated['arqueo_efectivo_bs']) ? (float) $validated['arqueo_efectivo_bs'] : null,
                isset($validated['arqueo_efectivo_usd']) ? (float) $validated['arqueo_efectivo_usd'] : null,
            );
        } catch (AuditValidationException|AuditWriteException $e) {
            // La auditoría tiene su propio render (422 motivo inválido / 500
            // fallo de escritura); no debe caer en el 422 genérico de negocio.
            throw $e;
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $cierre = $resultado['cierre']->load('taquilla.grupo.banca');

        return response()->json(
            $cierre->toArray() + ['reclosed' => $resultado['reclosed']],
            201
        );
    }

    /**
     * Corregir un cierre ya emitido (manual o automático).
     *
     * Autorización por `CierrePolicy::update`; 404 si el cierre no existe.
     * El PIN es obligatorio (`digits_between:4,8`) y el motivo también; el
     * arqueo es opcional por moneda y solo se toca si la clave viene en el
     * payload (`null` presente limpia, ausente conserva).
     *
     * Errores: clave ausente o con formato inválido → 422 de validación;
     * clave incorrecta → 422 del servicio; clave bloqueada → 423 con
     * `bloqueada_hasta`; motivo inválido → 422 de auditoría; sin tasa → 422;
     * fallo de escritura de auditoría → 500 con rollback.
     */
    public function corregir(Request $request, CierreCaja $cierre)
    {
        $this->authorize('update', $cierre);

        $validated = $request->validate([
            'clave_cierre' => 'required|digits_between:4,8',
            'reason_code' => 'required|string|max:64',
            'reason_text' => 'nullable|string|max:500',
            'arqueo_efectivo_bs' => 'nullable|numeric|min:0',
            'arqueo_efectivo_usd' => 'nullable|numeric|min:0',
        ]);

        $arqueo = [];

        foreach (['arqueo_efectivo_bs', 'arqueo_efectivo_usd'] as $moneda) {
            if (array_key_exists($moneda, $validated)) {
                $arqueo[$moneda] = $validated[$moneda] === null ? null : (float) $validated[$moneda];
            }
        }

        try {
            $corregido = $this->cierreService->corregirCierre(
                $cierre,
                $request->user()->id,
                $validated['clave_cierre'],
                $validated['reason_code'],
                $validated['reason_text'] ?? null,
                $arqueo,
            );
        } catch (AuditValidationException|AuditWriteException $e) {
            throw $e;
        } catch (ClaveCierreInvalidaException $e) {
            if ($e->motivo === ClaveCierreInvalidaException::LOCKOUT) {
                return response()->json([
                    'message' => $e->getMessage(),
                    'bloqueada_hasta' => $e->bloqueadaHasta?->format('c'),
                ], 423);
            }

            return response()->json(['message' => $e->getMessage()], 422);
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json($corregido->load('taquilla.grupo.banca', 'creador'), 200);
    }

    /**
     * Listar cierres de caja con alcance jerárquico por rol.
     */
    public function index(Request $request)
    {
        $query = CierreCaja::query();

        if (($error = $this->scopeCierresPara($request->user(), $query)) !== null) {
            return $error;
        }

        return response()->json(
            $this->cierreService->listarCierres($query, (int) $request->input('per_page', 20))
        );
    }

    /**
     * Preview read-only del período actual de una taquilla (AD-8):
     * misma autorización que store, no persiste nada.
     */
    public function actual(Request $request)
    {
        $user = $request->user();

        $taquillaId = $this->resolveTaquillaParaCierre($user, $request);

        try {
            $preview = $this->cierreService->previsualizar($taquillaId);
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json($preview);
    }

    /**
     * Rollup semanal de los diarios persistidos (AD-5), con el mismo
     * alcance jerárquico que index. `taquilla_id` es opcional para roles
     * administrativos (filtra su alcance; fuera de él → 403); el rol
     * taquilla siempre consulta su propia taquilla.
     */
    public function semanal(Request $request)
    {
        $user = $request->user();

        $request->validate([
            'fecha' => 'nullable|date',
            'fecha_desde' => 'nullable|date',
            'fecha_hasta' => 'nullable|date',
        ]);

        $query = CierreCaja::query();

        if (($error = $this->scopeCierresPara($user, $query)) !== null) {
            return $error;
        }

        if ($request->filled('taquilla_id')) {
            $taquilla = Taquilla::find((int) $request->input('taquilla_id'));

            if (! $taquilla) {
                return response()->json(['message' => 'Taquilla no encontrada.'], 404);
            }

            $this->assertTaquillaEnAlcance($user, $taquilla);
            $query->where('taquilla_id', $taquilla->id);
        }

        $ventana = $this->resolveVentanaSemanal($request);

        $reporte = $this->cierreService->reporteSemanal($query, $ventana['desde'], $ventana['hasta']);

        return response()->json([
            'fecha_desde' => $ventana['fecha_desde'],
            'fecha_hasta' => $ventana['fecha_hasta'],
        ] + $reporte);
    }

    /**
     * Ver el detalle de un cierre dentro del alcance del rol.
     */
    public function show(Request $request, CierreCaja $cierre)
    {
        $this->authorizeCierreAccess($request->user(), $cierre);

        return response()->json($cierre->load('taquilla.grupo.banca', 'creador'));
    }

    // --- Métodos de autorización ---

    /**
     * Acotar la consulta de cierres al alcance jerárquico del rol
     * (misma lógica que index).
     *
     * La escalera y los mensajes de vínculo faltante viven en
     * `AlcanceService` (contrato `ENTIDADES`). El 403 se sigue devolviendo
     * como `JsonResponse` con solo `message` para preservar el cuerpo
     * actual, ya que `denegar()` (abort) añadiría metadata de depuración.
     *
     * @return JsonResponse|null respuesta 403, o null si el alcance se aplicó
     */
    private function scopeCierresPara($user, $query): ?JsonResponse
    {
        try {
            $this->alcance->applyToCierres(
                $query,
                $user,
                'No tienes permisos para ver cierres de caja.'
            );
        } catch (HttpExceptionInterface $e) {
            if ($e->getStatusCode() !== 403) {
                throw $e;
            }

            return response()->json(['message' => $e->getMessage()], 403);
        }

        return null;
    }

    /**
     * Verificar que una taquilla esté dentro del alcance jerárquico del rol
     * (violación → 403).
     *
     * Se mantiene explícita a propósito: `AlcanceService::puedeOperarTaquilla`
     * usa el mismo orden `CIERRE_ITEM`, pero su rama `agencia` acepta agencias
     * del mismo grupo, mientras este contrato exige que la agencia sea dueña
     * de la taquilla. `puedeGestionar('taquilla')` también queda descartada
     * porque su orden es `ENTIDADES` (taquilla al final) y perdería la
     * precedencia taquilla-first de este método.
     */
    private function assertTaquillaEnAlcance($user, Taquilla $taquilla): void
    {
        if ($user->hasRole('taquilla')) {
            if (! $user->ambito()->taquillaId() || (int) $user->ambito()->taquillaId() !== (int) $taquilla->id) {
                abort(403, 'No tienes acceso a la caja de esta taquilla.');
            }

            return;
        }

        if ($user->hasRole('super_master')) {
            if (! $this->alcance->puedeOperarTaquilla($user, $taquilla)) {
                abort(403, 'No tienes acceso a la caja de esta taquilla.');
            }

            return;
        }

        if ($user->hasRole('master')) {
            $bancaId = $taquilla->grupo?->banca_id;
            if ($bancaId === null || ! $this->alcance->puedeAccederABanca($user, (int) $bancaId)) {
                abort(403, 'No tienes acceso a la caja de esta taquilla.');
            }

            return;
        }

        if ($user->hasRole('agencia')) {
            if (! $user->ambito()->agenciaId() || $user->ambito()->agenciaId() != $taquilla->agencia_id) {
                abort(403, 'No tienes acceso a la caja de esta taquilla.');
            }

            return;
        }

        if ($user->hasRole('banca')) {
            if (! $user->ambito()->bancaId() || $user->ambito()->bancaId() != $taquilla->grupo?->banca_id) {
                abort(403, 'No tienes acceso a la caja de esta taquilla.');
            }

            return;
        }

        if ($user->hasRole('grupo')) {
            if (! $user->ambito()->grupoId() || $user->ambito()->grupoId() != $taquilla->grupo_id) {
                abort(403, 'No tienes acceso a la caja de esta taquilla.');
            }

            return;
        }

        abort(403, 'No tienes acceso a la caja de esta taquilla.');
    }

    /**
     * Resolver la ventana semanal (AD-5):
     * - `fecha` (ancla): semana calendario lunes–domingo en America/Caracas.
     * - `fecha_desde` + `fecha_hasta`: rango ad-hoc, ambos inclusivos a nivel
     *   de día; internamente [desde, fecha_hasta + 1 día).
     * Ambos modos son mutuamente excluyentes (XOR); default: hoy.
     *
     * @return array{desde: Carbon, hasta: Carbon, fecha_desde: string, fecha_hasta: string}
     */
    private function resolveVentanaSemanal(Request $request): array
    {
        $fecha = $request->input('fecha');
        $desde = $request->input('fecha_desde');
        $hasta = $request->input('fecha_hasta');

        $tieneRango = $desde !== null || $hasta !== null;

        if ($tieneRango) {
            if ($desde === null || $hasta === null) {
                abort(422, 'fecha_desde y fecha_hasta deben enviarse juntos.');
            }

            if ($fecha !== null) {
                abort(422, 'Los parámetros fecha y fecha_desde/fecha_hasta son mutuamente excluyentes.');
            }

            $inicio = Carbon::parse($desde)->startOfDay();
            $fin = Carbon::parse($hasta)->startOfDay()->addDay();

            return [
                'desde' => $inicio,
                'hasta' => $fin,
                'fecha_desde' => $inicio->toDateString(),
                'fecha_hasta' => $fin->copy()->subDay()->toDateString(),
            ];
        }

        $ancla = $fecha !== null ? Carbon::parse($fecha) : now();
        $inicio = $ancla->copy()->startOfWeek(Carbon::MONDAY)->startOfDay();
        $fin = $inicio->copy()->addDays(7);

        return [
            'desde' => $inicio,
            'hasta' => $fin,
            'fecha_desde' => $inicio->toDateString(),
            'fecha_hasta' => $fin->copy()->subDay()->toDateString(),
        ];
    }

    /**
     * Resolver la taquilla a cerrar según el rol del usuario.
     *
     * @return int taquilla_id autorizada
     */
    private function resolveTaquillaParaCierre($user, Request $request): int
    {
        // La taquilla (rol taquilla) cierra su propia caja
        if ($user->hasRole('taquilla')) {
            if (! $user->ambito()->taquillaId()) {
                abort(403, 'No tienes una taquilla asociada.');
            }

            if ($request->filled('taquilla_id') && (int) $request->taquilla_id !== (int) $user->ambito()->taquillaId()) {
                abort(403, 'Solo puedes cerrar la caja de tu propia taquilla.');
            }

            return (int) $user->ambito()->taquillaId();
        }

        // Roles administrativos: deben indicar la taquilla a cerrar
        $validated = $request->validate([
            'taquilla_id' => 'required|integer|exists:taquillas,id',
        ]);

        $taquilla = Taquilla::find($validated['taquilla_id']);

        if ($user->hasRole('super_master')) {
            if (! $this->alcance->puedeOperarTaquilla($user, $taquilla)) {
                abort(403, 'No tienes acceso a la caja de esta taquilla.');
            }

            return $taquilla->id;
        }

        // El master solo cierra cajas de taquillas de sus bancas
        if ($user->hasRole('master')) {
            $bancaId = $taquilla->grupo?->banca_id;
            if ($bancaId === null || ! $this->alcance->puedeAccederABanca($user, (int) $bancaId)) {
                abort(403, 'No tienes acceso a la caja de esta taquilla.');
            }

            return $taquilla->id;
        }

        // La agencia (local) puede cerrar la caja de cualquiera de sus taquillas
        if ($user->hasRole('agencia')) {
            if (! $user->ambito()->agenciaId() || $user->ambito()->agenciaId() != $taquilla->agencia_id) {
                abort(403, 'No tienes acceso a la caja de esta taquilla.');
            }

            return $taquilla->id;
        }

        if ($user->hasRole('banca')) {
            if (! $user->ambito()->bancaId() || $user->ambito()->bancaId() != $taquilla->grupo?->banca_id) {
                abort(403, 'No tienes acceso a la caja de esta taquilla.');
            }

            return $taquilla->id;
        }

        if ($user->hasRole('grupo')) {
            if (! $user->ambito()->grupoId() || $user->ambito()->grupoId() != $taquilla->grupo_id) {
                abort(403, 'No tienes acceso a la caja de esta taquilla.');
            }

            return $taquilla->id;
        }

        abort(403, 'No tienes permiso para ejecutar cierres de caja.');
    }

    /**
     * Verificar acceso jerárquico a un cierre.
     *
     * Delega en `AlcanceService::alcanceDeEntidad('cierre')`: la matriz de
     * `cierreVisible` reproduce el orden `ENTIDADES`
     * (super_master → master → banca → grupo → agencia → taquilla) y los
     * mismos predicados de esta verificación.
     */
    private function authorizeCierreAccess($user, CierreCaja $cierre): void
    {
        if (! $this->alcance->alcanceDeEntidad($user, 'cierre', $cierre)) {
            $this->alcance->denegar('No tienes acceso a este cierre.');
        }
    }
}
