<?php

namespace App\Http\Controllers\Api;

use App\Audit\AuditAction;
use App\Audit\AuditEventData;
use App\Audit\AuditReason;
use App\Audit\AuditRecorder;
use App\Audit\AuditScopeResolver;
use App\Http\Controllers\Controller;
use App\Models\Participacion;
use App\Models\User;
use App\Services\ArbolEntidadesService;
use App\Services\ParticipacionAsignacionInvalida;
use App\Services\ParticipacionConsultaService;
use App\Services\ParticipacionService;
use App\Support\Scope\AlcanceService;
use DateTimeImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Lotto\Kernel\Compartido\Domain\Moneda;
use Lotto\Kernel\Jerarquia\Domain\EntidadRef;
use Lotto\Kernel\Participaciones\Domain\Periodo;
use Lotto\Kernel\Participaciones\Domain\Porcentaje;

/**
 * Participación de ganancias (D-13).
 *
 * Lectura por árbol, asignación de porcentajes e historial. Las consultas
 * no persisten distribuciones: cada una recalcula. `consulta` reparte la
 * ganancia total del sistema según la participación asignada;
 * `consultaGenerada` reparte solo la ganancia de las taquillas del subárbol.
 */
final class ParticipacionController extends Controller
{
    public function __construct(
        private readonly ParticipacionService $participaciones,
        private readonly ArbolEntidadesService $arbol,
        private readonly ParticipacionConsultaService $consulta,
        private readonly AlcanceService $alcance,
        private readonly AuditRecorder $recorder,
        private readonly AuditScopeResolver $scopeResolver,
    ) {}

    public function estado(Request $request, string $tipo, int $id): JsonResponse
    {
        $modelo = $this->entidad($tipo, $id);

        if (! $this->alcance->alcanceDeEntidad($request->user(), $tipo, $modelo)) {
            abort(403, 'No tienes acceso a la participación de esta entidad.');
        }

        $fecha = $this->fecha((string) $request->query('fecha', now()->toDateString()));
        $juegoId = $this->juegoId($request);

        $estado = $this->participaciones->estado(new EntidadRef($tipo, $id), $juegoId, $fecha);

        return response()->json([
            'entidad' => ['tipo' => $tipo, 'id' => $id],
            'activa' => (bool) $modelo->getAttribute('active'),
            'fecha' => $fecha->format('Y-m-d'),
            'juego_id' => $juegoId,
            'asignado_bps' => $estado['asignado']->bps,
            'asignado' => $estado['asignado']->aPorcentaje(),
            'retenido_bps' => $estado['retenido']->bps,
            'retenido' => $estado['retenido']->aPorcentaje(),
            'disponible_bps' => $estado['disponible']->bps,
            'disponible' => $estado['disponible']->aPorcentaje(),
            'hijos' => $estado['hijos'],
        ]);
    }

    public function consulta(Request $request): JsonResponse
    {
        [$tipo, $id, $periodo, $juegoId, $moneda] = $this->consultaValidada($request);

        $resultado = $this->consulta->consulta(
            new EntidadRef($tipo, $id),
            $periodo,
            $juegoId,
            $moneda,
        );

        return $this->respuestaConsulta($resultado, $tipo, $id, $periodo, $juegoId, $moneda, 'asignada');
    }

    public function consultaGenerada(Request $request): JsonResponse
    {
        [$tipo, $id, $periodo, $juegoId, $moneda] = $this->consultaValidada($request);

        $resultado = $this->consulta->consultaGenerada(
            new EntidadRef($tipo, $id),
            $periodo,
            $juegoId,
            $moneda,
        );

        return $this->respuestaConsulta($resultado, $tipo, $id, $periodo, $juegoId, $moneda, 'generada');
    }

    /**
     * @return array{0: string, 1: int, 2: Periodo, 3: int|null, 4: Moneda}
     */
    private function consultaValidada(Request $request): array
    {
        $validated = $request->validate([
            'tipo' => 'required|in:super_master,master,banca,grupo,agencia,taquilla',
            'id' => 'required|integer|min:1',
            'desde' => 'required|date',
            'hasta' => 'required|date',
            'juego_id' => 'nullable|integer|exists:juegos,id',
            'moneda' => 'required|in:bs,usd',
        ]);

        $tipo = (string) $validated['tipo'];
        $id = (int) $validated['id'];
        $modelo = $this->entidad($tipo, $id);

        if (! $this->alcance->alcanceDeEntidad($request->user(), $tipo, $modelo)) {
            abort(403, 'No tienes acceso a esta entidad.');
        }

        $periodo = new Periodo(
            new DateTimeImmutable((string) $validated['desde'].' 00:00:00'),
            new DateTimeImmutable((string) $validated['hasta'].' 23:59:59'),
        );

        return [
            $tipo,
            $id,
            $periodo,
            isset($validated['juego_id']) ? (int) $validated['juego_id'] : null,
            Moneda::from((string) $validated['moneda']),
        ];
    }

    /**
     * @param  array{resumen: array<string, int>, distribucion: array<int, array<string, mixed>>}  $resultado
     */
    private function respuestaConsulta(
        array $resultado,
        string $tipo,
        int $id,
        Periodo $periodo,
        ?int $juegoId,
        Moneda $moneda,
        string $tipoConsulta,
    ): JsonResponse {
        return response()->json([
            'entidad' => ['tipo' => $tipo, 'id' => $id],
            'tipo_consulta' => $tipoConsulta,
            'periodo' => [
                'desde' => $periodo->desde->format('Y-m-d'),
                'hasta' => $periodo->hasta->format('Y-m-d'),
            ],
            'juego_id' => $juegoId,
            'moneda' => $moneda->value,
            'resumen' => $this->resumenFormateado($resultado['resumen']),
            'distribucion' => $resultado['distribucion'],
        ]);
    }

    public function update(Request $request, string $hijo_tipo, int $hijo_id): JsonResponse
    {
        $validated = $request->validate([
            'porcentaje' => 'required|numeric|min:0|max:100',
            'juego_id' => 'nullable|integer|exists:juegos,id',
            'reason_code' => ['required', Rule::enum(AuditReason::class)],
            'reason_text' => 'nullable|string|max:500',
        ]);

        $modeloHijo = $this->entidad($hijo_tipo, $hijo_id);
        $hijo = new EntidadRef($hijo_tipo, $hijo_id);
        $padre = $this->arbol->padreDe($hijo);

        if ($padre === null) {
            return response()->json(['message' => 'La entidad no tiene un padre en el árbol.'], 422);
        }

        $actor = $this->entidadDelActor($request->user());

        if ($actor === null || ! $actor->igualA($padre)) {
            return response()->json(['message' => 'Solo el padre directo puede asignar la participación.'], 403);
        }

        $juegoId = isset($validated['juego_id']) ? (int) $validated['juego_id'] : null;
        $antes = $this->participaciones->estado($padre, $juegoId, new DateTimeImmutable('now'));
        $porcentajeAnteriorBps = 0;

        foreach ($antes['hijos'] as $nodoHijo) {
            if ($nodoHijo['entidad']['tipo'] === $hijo->tipo && $nodoHijo['entidad']['id'] === $hijo->id) {
                $porcentajeAnteriorBps = (int) $nodoHijo['porcentaje_bps'];
            }
        }

        try {
            $estado = DB::transaction(function () use (
                $padre,
                $hijo,
                $juegoId,
                $validated,
                $request,
                $modeloHijo,
                $porcentajeAnteriorBps,
            ) {
                $nodo = $this->participaciones->asignar(
                    $padre,
                    $hijo,
                    $juegoId,
                    Porcentaje::desdePorcentaje($validated['porcentaje']),
                    $request->user()->id,
                    (string) $validated['reason_code'],
                    isset($validated['reason_text']) ? (string) $validated['reason_text'] : null,
                );

                $porcentajeNuevoBps = 0;

                foreach ($nodo->hijos as $nodoHijo) {
                    if ($nodoHijo->entidad->igualA($hijo)) {
                        $porcentajeNuevoBps = $nodoHijo->asignado->bps;
                    }
                }

                $event = (new AuditEventData(
                    action: AuditAction::ParticipacionUpdated,
                    entityType: $hijo->tipo,
                    entityId: $hijo->id,
                    scope: $this->scopeResolver->forModel($modeloHijo),
                    before: [
                        'padre' => ['tipo' => $padre->tipo, 'id' => $padre->id],
                        'hijo' => ['tipo' => $hijo->tipo, 'id' => $hijo->id],
                        'juego_id' => $juegoId,
                        'porcentaje_bps' => $porcentajeAnteriorBps,
                    ],
                    after: [
                        'padre' => ['tipo' => $padre->tipo, 'id' => $padre->id],
                        'hijo' => ['tipo' => $hijo->tipo, 'id' => $hijo->id],
                        'juego_id' => $juegoId,
                        'porcentaje_bps' => $porcentajeNuevoBps,
                    ],
                ))->withReason(
                    AuditReason::from($validated['reason_code']),
                    $validated['reason_text'] ?? null,
                );

                $this->recorder->critical(AuditAction::ParticipacionUpdated, $event);

                return $nodo;
            });
        } catch (ParticipacionAsignacionInvalida $e) {
            return $e->render($request);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'entidad' => ['tipo' => $padre->tipo, 'id' => $padre->id],
            'juego_id' => $juegoId,
            'asignado_bps' => $estado->asignado->bps,
            'asignado' => $estado->asignado->aPorcentaje(),
            'retenido_bps' => $estado->retenido($this->participaciones->politica())->bps,
            'hijos' => array_map(fn ($nodo): array => [
                'entidad' => ['tipo' => $nodo->entidad->tipo, 'id' => $nodo->entidad->id],
                'porcentaje_bps' => $nodo->asignado->bps,
                'porcentaje' => $nodo->asignado->aPorcentaje(),
                'activa' => $nodo->activa,
            ], $estado->hijos),
        ]);
    }

    public function historial(Request $request, string $hijo_tipo, int $hijo_id): JsonResponse
    {
        $modelo = $this->entidad($hijo_tipo, $hijo_id);

        if (! $this->alcance->alcanceDeEntidad($request->user(), $hijo_tipo, $modelo)) {
            abort(403, 'No tienes acceso a la participación de esta entidad.');
        }

        $query = Participacion::query()
            ->where('hijo_tipo', $hijo_tipo)
            ->where('hijo_id', $hijo_id)
            ->when($request->query('juego_id') !== null, fn ($q) => $q->where('juego_id', (int) $request->query('juego_id')))
            ->orderByDesc('vigente_desde')
            ->orderByDesc('id');

        $filas = $query->get();

        $actores = User::query()
            ->whereIn('id', $filas->pluck('created_by')->filter()->unique()->values())
            ->pluck('name', 'id');

        return response()->json([
            'data' => $filas->map(fn (Participacion $fila): array => [
                'id' => $fila->id,
                'padre' => ['tipo' => $fila->padre_tipo, 'id' => $fila->padre_id],
                'hijo' => ['tipo' => $fila->hijo_tipo, 'id' => $fila->hijo_id],
                'juego_id' => $fila->juego_id,
                'porcentaje_bps' => $fila->porcentaje_bps,
                'porcentaje_anterior_bps' => $fila->porcentaje_anterior_bps,
                'reason_code' => $fila->reason_code,
                'reason_text' => $fila->reason_text,
                'actor' => $fila->created_by !== null ? ($actores[$fila->created_by] ?? null) : null,
                'porcentaje' => Porcentaje::desdeBps($fila->porcentaje_bps)->aPorcentaje(),
                'vigente_desde' => $fila->vigente_desde?->toIso8601String(),
                'vigente_hasta' => $fila->vigente_hasta?->toIso8601String(),
            ])->all(),
        ]);
    }

    /**
     * @param  array{
     *     ventas_centavos: int,
     *     premios_centavos: int,
     *     premios_totales_centavos: int,
     *     premios_vencidos_centavos: int,
     *     ganancia_centavos: int
     * }  $resumen
     * @return array<string, mixed>
     */
    private function resumenFormateado(array $resumen): array
    {
        return [
            'ventas_centavos' => $resumen['ventas_centavos'],
            'ventas' => number_format($resumen['ventas_centavos'] / 100, 2, '.', ''),
            // Lo visible es solo lo pagado. El total (incluidos vencidos)
            // se usa internamente para la ganancia y queda en la auditoría
            // del job de expiración; no se expone en esta respuesta.
            'premios_centavos' => $resumen['premios_centavos'],
            'premios' => number_format($resumen['premios_centavos'] / 100, 2, '.', ''),
            'ganancia_centavos' => $resumen['ganancia_centavos'],
            'ganancia' => number_format($resumen['ganancia_centavos'] / 100, 2, '.', ''),
        ];
    }

    private function entidadDelActor(User $user): ?EntidadRef
    {
        $entidad = $user->operador?->entidad;

        if ($entidad !== null) {
            $tipo = $this->arbol->tipoDe($entidad);

            return $tipo !== null
                ? new EntidadRef($tipo, (int) $entidad->getKey())
                : null;
        }

        $tipo = match (true) {
            $user->ambito()->bancaId() !== null => 'banca',
            $user->ambito()->grupoId() !== null => 'grupo',
            $user->ambito()->agenciaId() !== null => 'agencia',
            $user->ambito()->taquillaId() !== null => 'taquilla',
            default => null,
        };

        if ($tipo === null) {
            return null;
        }

        $id = match ($tipo) {
            'banca' => (int) $user->ambito()->bancaId(),
            'grupo' => (int) $user->ambito()->grupoId(),
            'agencia' => (int) $user->ambito()->agenciaId(),
            'taquilla' => (int) $user->ambito()->taquillaId(),
        };

        return new EntidadRef($tipo, $id);
    }

    private function entidad(string $tipo, int $id): Model
    {
        $modelo = $this->arbol->entidad(new EntidadRef($tipo, $id));

        if ($modelo === null) {
            abort(404, 'Tipo de entidad no soportado.');
        }

        return $modelo;
    }

    private function fecha(string $fecha): DateTimeImmutable
    {
        $valor = DateTimeImmutable::createFromFormat('!Y-m-d', $fecha);

        if ($valor === false) {
            abort(422, 'La fecha debe tener formato Y-m-d.');
        }

        return $valor;
    }

    private function juegoId(Request $request): ?int
    {
        $juegoId = $request->query('juego_id');

        return $juegoId !== null && $juegoId !== '' ? (int) $juegoId : null;
    }
}
