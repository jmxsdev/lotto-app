<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\TicketAnulacionException;
use App\Http\Controllers\Controller;
use App\Models\Apuesta;
use App\Models\Pago;
use App\Models\Resultado;
use App\Models\Ticket;
use App\Models\User;
use App\Services\ApuestaService;
use App\Services\JuegoPluginManager;
use App\Services\PremiosEngine;
use App\Services\TicketAnulacionService;
use App\Support\Scope\AlcanceService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class TicketController extends Controller
{
    protected ApuestaService $apuestaService;

    protected TicketAnulacionService $ticketAnulacionService;

    public function __construct(
        ApuestaService $apuestaService,
        TicketAnulacionService $ticketAnulacionService,
        private readonly AlcanceService $alcance
    ) {
        $this->apuestaService = $apuestaService;
        $this->ticketAnulacionService = $ticketAnulacionService;
    }

    public function index(Request $request)
    {
        $user = $request->user();
        $this->autorizarScope($user);

        $query = Ticket::withTrashed()
            ->where(function ($q) {
                // fix/taquilla-fixes: los anulados se soft-deletean con
                // estado='anulada' y deben seguir VISIBLES en el historial
                // (badge ANULADA, filtro ?estado=anulada); cualquier otro
                // soft-delete del ticket permanece oculto.
                $q->whereNull('deleted_at')->orWhere('estado', 'anulada');
            })
            ->with(['apuestas.juego', 'apuestas.detalles', 'taquilla'])
            ->withCount(['apuestas as ganadoras_count' => function ($q) {
                $q->whereHas('detalles', function ($q2) {
                    $q2->whereNotNull('premio_ganado')
                        ->orWhereNotNull('premio_ganado_usd');
                });
            }])
            ->latest();

        // Scoping jerárquico por rol (fuente única: AlcanceService, TICKETS).
        $query = $this->alcance->applyToTickets($query, $user);

        if ($request->has('estado')) {
            $query->where('estado', $request->estado);
        }
        if ($request->has('ticket_code')) {
            $query->where('ticket_code', 'like', '%'.$request->ticket_code.'%');
        }
        if ($request->has('fecha_desde')) {
            $query->whereDate('created_at', '>=', $request->fecha_desde);
        }
        if ($request->has('fecha_hasta')) {
            $query->whereDate('created_at', '<=', $request->fecha_hasta);
        }

        $tickets = $query->paginate($request->input('per_page', 25));

        $tickets->getCollection()->transform(function ($ticket) {
            $ticket->tiene_ganadores = $ticket->ganadoras_count > 0;
            // S2 taquilla-operativa: ventana de anulación EFECTIVA (cascada
            // taquilla → grupo → banca → 5); el front la usa tal cual, sin
            // hardcodear 5.
            $ticket->tiempo_eliminacion_efectivo = $this->apuestaService->getEffectiveTiempoEliminacion($ticket->taquilla_id);
            $this->adjuntarSorteosMulti($ticket);

            return $ticket;
        });

        return response()->json(['data' => $tickets]);
    }

    public function show(Request $request, Ticket $ticket)
    {
        $user = $request->user();
        $this->autorizarScope($user);

        if (! $this->alcance->alcanceDeEntidad($user, 'ticket', $ticket)) {
            return response()->json(['message' => 'No autorizado.'], 403);
        }

        $ticket->load(['apuestas.juego', 'apuestas.detalles', 'taquilla']);
        $ticket->load(['apuestas.juego', 'apuestas.detalles', 'taquilla']);
        $ticket->loadCount(['apuestas as ganadoras_count' => function ($q) {
            $q->whereHas('detalles', function ($q2) {
                $q2->whereNotNull('premio_ganado')
                    ->orWhereNotNull('premio_ganado_usd');
            });
        }]);
        $ticket->tiene_ganadores = $ticket->ganadoras_count > 0;
        // S2 taquilla-operativa: ventana de anulación efectiva en show también.
        $ticket->tiempo_eliminacion_efectivo = $this->apuestaService->getEffectiveTiempoEliminacion($ticket->taquilla_id);
        $this->adjuntarSorteosMulti($ticket);

        return response()->json(['data' => $ticket]);
    }

    public function store(Request $request)
    {
        $user = $request->user();

        if (! $user->taquilla_id) {
            return response()->json([
                'message' => 'Solo las taquillas pueden crear tickets.',
            ], 403);
        }

        $request->validate([
            'lines' => 'required|array|min:1',
            // Cada línea debe ser un objeto: sin esta regla, un elemento
            // escalar pasaría las reglas `nullable` y rompería el foreach.
            'lines.*' => 'required|array',
            // La identidad del juego viaja por `juego_slug` (preferido) o por
            // `juego_id` legacy: los ids del catálogo embebido pueden no
            // coincidir con una BD sembrada desde cero.
            'lines.*.juego_id' => 'nullable|integer',
            'lines.*.juego_slug' => 'nullable|string|max:120',
            'lines.*.amount_bs' => 'numeric|min:0',
            'lines.*.amount_usd' => 'numeric|min:0',
            'lines.*.combinacion' => 'nullable|array',
            'metodo_pago' => ['nullable', Rule::in(Pago::METODOS_PAGO)],
        ]);

        foreach ($request->lines as $indice => $line) {
            if (blank($line['juego_slug'] ?? null) && blank($line['juego_id'] ?? null)) {
                throw ValidationException::withMessages([
                    "lines.{$indice}.juego_slug" => 'Cada línea debe indicar juego_slug o juego_id.',
                ]);
            }
        }

        // Validar monedas del ticket completo antes de entrar a la transacción
        $hasBs = false;
        $hasUsd = false;
        foreach ($request->lines as $line) {
            $lineBs = (float) ($line['amount_bs'] ?? 0);
            $lineUsd = (float) ($line['amount_usd'] ?? 0);
            if ($lineBs > 0) {
                $hasBs = true;
            }
            if ($lineUsd > 0) {
                $hasUsd = true;
            }
            if ($lineBs > 0 && $lineUsd > 0) {
                $hasBs = true;
                $hasUsd = true;
                break;
            }
        }

        if ($hasBs || $hasUsd) {
            $monedas = $this->apuestaService->getEffectiveMonedas($user->taquilla_id);
            if ($hasUsd && ! $monedas['usd']) {
                return response()->json([
                    'message' => 'Moneda USD no permitida para esta taquilla.',
                ], 422);
            }
            if ($hasBs && ! $monedas['bs']) {
                return response()->json([
                    'message' => 'Moneda BS no permitida para esta taquilla.',
                ], 422);
            }
            if ($hasBs && $hasUsd && (! $monedas['bs'] || ! $monedas['usd'])) {
                return response()->json([
                    'message' => 'Ambas monedas deben estar habilitadas para tickets mixtos.',
                ], 422);
            }
        }

        try {
            $ticket = DB::transaction(function () use ($request, $user) {
                $ticket = Ticket::create([
                    'taquilla_id' => $user->taquilla_id,
                    'total_bs' => 0,
                    'total_usd' => 0,
                    'estado' => 'pendiente',
                ]);

                $totalBs = 0;
                $totalUsd = 0;

                foreach ($request->lines as $line) {
                    $line['metodo_pago'] = $request->input('metodo_pago');

                    $apuesta = $this->apuestaService->createApuesta(
                        $line,
                        $user->taquilla_id,
                        $user->id,
                        $ticket->id
                    );

                    $totalBs += (float) ($line['amount_bs'] ?? 0);
                    $totalUsd += (float) ($line['amount_usd'] ?? 0);
                }

                $ticket->update([
                    'total_bs' => $totalBs,
                    'total_usd' => $totalUsd,
                ]);

                return $ticket;
            });

            return response()->json([
                'message' => 'Ticket creado exitosamente.',
                'data' => $ticket->load(['apuestas.juego', 'taquilla']),
            ], 201);

        } catch (\RuntimeException $e) {
            return response()->json([
                'message' => $e->getMessage(),
            ], 422);
        } catch (\Exception $e) {
            return response()->json([
                'message' => 'Error interno al procesar el ticket.',
            ], 500);
        }
    }

    /**
     * Anular un ticket pre-sorteo y registrar su devolución (WU3-A).
     *
     * Toda la regla de negocio (estado, ventana, ownership por línea) y la
     * transacción viven en `TicketAnulacionService`; el controller solo valida
     * el body opcional y mapea la excepción de dominio a HTTP.
     */
    public function destroy(Request $request, Ticket $ticket)
    {
        $request->validate([
            'metodo_pago' => ['nullable', Rule::in(Pago::METODOS_PAGO)],
            'referencia' => 'nullable|string|max:255',
            'motivo' => 'required|string|max:255',
        ]);

        try {
            $resultado = $this->ticketAnulacionService->anularTicket(
                $ticket,
                $request->user(),
                [
                    'metodo_pago' => $request->input('metodo_pago'),
                    'referencia' => $request->input('referencia'),
                    'motivo' => $request->input('motivo'),
                    'ip' => $request->ip(),
                    'user_agent' => $request->header('User-Agent'),
                ]
            );
        } catch (TicketAnulacionException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], $e->status);
        }

        return response()->json([
            'success' => true,
            'message' => 'Ticket anulado correctamente.',
            'data' => [
                'ticket_id' => $resultado['ticket_id'],
                'apuestas' => $resultado['apuestas_count'],
                'devoluciones' => $resultado['devoluciones'],
                'total_bs' => $resultado['total_bs'],
                'total_usd' => $resultado['total_usd'],
            ],
        ]);
    }

    public function ganadores(Request $request)
    {
        $request->validate(['fecha' => 'required|date_format:Y-m-d']);

        $user = $request->user();
        $this->autorizarScope($user);
        $fecha = $request->fecha;

        $resultados = Resultado::with('juego')
            ->whereDate('fecha_sorteo', $fecha)
            ->get();

        if ($resultados->isEmpty()) {
            return response()->json(['data' => [], 'message' => 'No hay resultados para esta fecha.']);
        }

        $ganadores = [];
        $pluginManager = app(JuegoPluginManager::class);

        foreach ($resultados as $resultado) {
            $horaSorteo = $resultado->hora_sorteo;
            if ($horaSorteo && preg_match('/AM|PM/i', $horaSorteo)) {
                $horaSorteo = Carbon::createFromFormat('h:i A', trim($horaSorteo))->format('H:i:s');
            }

            $apuestasQuery = Apuesta::with(['ticket', 'juego'])
                ->where('juego_id', $resultado->juego_id)
                // Incluye `pagada`: Ganadores muestra premios pagados y
                // pendientes; el estado del ticket decide si se puede pagar.
                ->whereIn('estado', ['pendiente', 'ganadora', 'pagada'])
                ->whereDate('sorteo_hora', $fecha)
                ->whereTime('sorteo_hora', $horaSorteo);

            // Scoping jerárquico por rol (fuente única: AlcanceService, TICKETS).
            $apuestasQuery = $this->alcance->applyToTickets($apuestasQuery, $user);

            $apuestas = $apuestasQuery->get();

            foreach ($apuestas as $apuesta) {
                $combinacion = $apuesta->combinacion;
                if (is_string($combinacion)) {
                    $combinacion = json_decode($combinacion, true);
                }

                // N7/REQ1: el premio lo decide el MOTOR (manager → PremiosEngine),
                // nunca el plugin directo (no normaliza acentos ni aplica comodines).
                $premio = $pluginManager->calcularPremio(
                    $resultado->juego,
                    ['combinacion' => $combinacion ?? [], 'amount_bs' => (float) $apuesta->amount_bs, 'amount_usd' => (float) $apuesta->amount_usd],
                    ['numeros_ganadores' => $resultado->numeros_ganadores]
                );

                if (($premio['premio_bs'] ?? 0) > 0 || ($premio['premio_usd'] ?? 0) > 0) {
                    $ticketCode = $apuesta->ticket?->ticket_code ?? $apuesta->ticket_code;
                    $ticketId = $apuesta->ticket_id;

                    if (! isset($ganadores[$ticketCode])) {
                        $ganadores[$ticketCode] = [
                            'ticket_code' => $ticketCode,
                            'ticket_id' => $ticketId,
                            'juego' => $apuesta->juego?->name,
                            'fecha_sorteo' => $fecha,
                            'jugadas_ganadoras' => 0,
                            'premio_total_bs' => 0,
                            'premio_total_usd' => 0,
                            'jugadas' => [],
                            // Pagado/pendiente explícito para que Ganadores
                            // muestre ambos y decida si ofrece Pagar o
                            // Imprimir comprobante.
                            'pagado' => $apuesta->ticket?->estado === 'pagada',
                            'ticket_created_at' => $apuesta->ticket?->created_at?->toIso8601String(),
                        ];
                    }

                    $ganadores[$ticketCode]['jugadas_ganadoras']++;
                    $ganadores[$ticketCode]['premio_total_bs'] += $premio['premio_bs'] ?? 0;
                    $ganadores[$ticketCode]['premio_total_usd'] += $premio['premio_usd'] ?? 0;
                    $ganadores[$ticketCode]['jugadas'][] = [
                        'apuesta_id' => $apuesta->id,
                        'combinacion' => $combinacion,
                        'amount_bs' => (float) $apuesta->amount_bs,
                        'amount_usd' => (float) $apuesta->amount_usd,
                        'total_bs_equivalent' => (float) $apuesta->total_bs_equivalent,
                        'sorteo_hora' => $apuesta->sorteo_hora?->format('Y-m-d H:i:s'),
                        'premio_bs' => $premio['premio_bs'] ?? 0,
                        'premio_usd' => $premio['premio_usd'] ?? 0,
                        'multiplicador' => $pluginManager->getMultiplicador($resultado->juego),
                        'estado' => $apuesta->estado,
                    ];
                }
            }
        }

        // Tripleta multi-sorteo: no pertenece a un único `sorteo_hora`. Se
        // agrega con el premio ya persistido al liquidar (evita recalcular y
        // duplicar). La evidencia vive en `resultado_ids`.
        $multiQuery = Apuesta::with(['ticket', 'juego', 'detalles'])
            ->whereIn('estado', ['ganadora', 'pagada'])
            ->whereDate('sorteo_hora', $fecha)
            ->whereNotNull('resultado_ids');

        // Scoping jerárquico por rol (fuente única: AlcanceService, TICKETS).
        $multiQuery = $this->alcance->applyToTickets($multiQuery, $user);

        foreach ($multiQuery->get() as $apuesta) {
            $combinacion = $apuesta->combinacion;
            if (is_string($combinacion)) {
                $combinacion = json_decode($combinacion, true);
            }

            if (! $this->esMultiSorteo($combinacion ?? [])) {
                continue;
            }

            $detalle = $apuesta->detalles->first();
            $premioBs = (float) ($detalle?->premio_ganado ?? 0);
            $premioUsd = (float) ($detalle?->premio_ganado_usd ?? 0);

            if ($premioBs <= 0 && $premioUsd <= 0) {
                continue;
            }

            $ticketCode = $apuesta->ticket?->ticket_code ?? $apuesta->ticket_code;
            $ticketId = $apuesta->ticket_id;
            // Tripleta multi-sorteo: horas de los 3 resultados que acertaron
            // (evidencia de `resultado_ids`), no la hora de venta.
            $sorteos = $this->horasDeResultados($apuesta->resultado_ids ?? []);

            if (! isset($ganadores[$ticketCode])) {
                $ganadores[$ticketCode] = [
                    'ticket_code' => $ticketCode,
                    'ticket_id' => $ticketId,
                    'juego' => $apuesta->juego?->name,
                    'fecha_sorteo' => $fecha,
                    'jugadas_ganadoras' => 0,
                    'premio_total_bs' => 0,
                    'premio_total_usd' => 0,
                    'jugadas' => [],
                    'pagado' => $apuesta->ticket?->estado === 'pagada',
                    'ticket_created_at' => $apuesta->ticket?->created_at?->toIso8601String(),
                ];
            }

            $ganadores[$ticketCode]['jugadas_ganadoras']++;
            $ganadores[$ticketCode]['premio_total_bs'] += $premioBs;
            $ganadores[$ticketCode]['premio_total_usd'] += $premioUsd;
            $ganadores[$ticketCode]['jugadas'][] = [
                'apuesta_id' => $apuesta->id,
                'combinacion' => $combinacion,
                'amount_bs' => (float) $apuesta->amount_bs,
                'amount_usd' => (float) $apuesta->amount_usd,
                'total_bs_equivalent' => (float) $apuesta->total_bs_equivalent,
                'sorteo_hora' => $apuesta->sorteo_hora?->format('Y-m-d H:i:s'),
                'sorteos' => $sorteos,
                'premio_bs' => $premioBs,
                'premio_usd' => $premioUsd,
                'multiplicador' => (new PremiosEngine)->multiplicadorPara($apuesta->juego, 'tripleta'),
                'estado' => $apuesta->estado,
            ];
        }

        return response()->json(['data' => array_values($ganadores)]);
    }

    /**
     * Fail-closed del scoping por rol (REQ-4): un usuario sin rol Spatie, o
     * con un rol fuera de catálogo, no tiene scope válido y se deniega.
     *
     * `master` ya tiene rama de scoping (#84, caso 4); `agencia` no está en el
     * middleware de `/tickets` y permanece fuera del contrato.
     */
    private function autorizarScope(User $user): void
    {
        if (! $user->hasAnyRole(['super_master', 'master', 'agencia', 'grupo', 'banca', 'taquilla'])) {
            abort(403, 'No autorizado.');
        }
    }

    /**
     * Tripleta multi-sorteo: adjunta las horas de los resultados que acertaron
     * (`resultado_ids`) a cada apuesta, para el comprobante de pago.
     *
     * Una sola consulta por ticket, sin importar cuántas apuestas multi-sorteo
     * tenga (el listado pagina 25 tickets y no debe multiplicar queries).
     */
    private function adjuntarSorteosMulti(Ticket $ticket): void
    {
        $conResultados = $ticket->apuestas
            ->filter(fn (Apuesta $apuesta) => ! empty($apuesta->resultado_ids));

        if ($conResultados->isEmpty()) {
            return;
        }

        $ids = $conResultados
            ->flatMap(fn (Apuesta $apuesta) => $apuesta->resultado_ids)
            ->unique()
            ->values()
            ->all();

        $horas = Resultado::whereIn('id', $ids)
            ->pluck('hora_sorteo', 'id')
            ->mapWithKeys(fn ($hora, $id) => [(int) $id => $this->horaCorta($hora)])
            ->all();

        foreach ($conResultados as $apuesta) {
            $sorteos = [];
            foreach ($apuesta->resultado_ids as $resultadoId) {
                if (isset($horas[(int) $resultadoId])) {
                    $sorteos[] = $horas[(int) $resultadoId];
                }
            }
            sort($sorteos);
            $apuesta->setAttribute('sorteos', $sorteos);
        }
    }

    /**
     * Horas `H:i` de los resultados que liquidaron una apuesta multi-sorteo,
     * ordenadas cronológicamente.
     *
     * @param  array<int, int|string>  $resultadoIds
     * @return array<int, string>
     */
    private function horasDeResultados(array $resultadoIds): array
    {
        if (empty($resultadoIds)) {
            return [];
        }

        return Resultado::whereIn('id', $resultadoIds)
            ->pluck('hora_sorteo')
            ->map(fn ($hora) => $this->horaCorta($hora))
            ->sort()
            ->values()
            ->all();
    }

    /**
     * Normaliza `resultados.hora_sorteo` a `H:i`. El contrato del catálogo es
     * "HH:MM" con cero a la izquierda (lo garantiza la migración
     * 2026_09_15_120000); el fallback protege datos históricos raros.
     */
    private function horaCorta(mixed $hora): string
    {
        try {
            return Carbon::parse((string) $hora)->format('H:i');
        } catch (\Throwable) {
            return substr((string) $hora, 0, 5);
        }
    }

    /**
     * @param  array<string, mixed>  $combinacion
     */
    private function esMultiSorteo(array $combinacion): bool
    {
        $selecciones = $combinacion['selecciones'] ?? [];

        return count($selecciones) >= 3
            && (($combinacion['modalidad'] ?? 'tripleta') === 'tripleta');
    }
}
