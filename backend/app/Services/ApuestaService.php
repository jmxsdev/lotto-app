<?php

namespace App\Services;

use App\Models\Agencia;
use App\Models\Apuesta;
use App\Models\DetalleApuesta;
use App\Models\ExchangeRate;
use App\Models\Grupo;
use App\Models\Juego;
use App\Models\JuegoHorario;
use App\Models\JuegoLimite;
use App\Models\JuegoOpcion;
use App\Models\Pago;
use App\Models\Resultado;
use App\Models\Taquilla;
use App\Models\Ticket;
use App\Models\User;
use App\Support\ReversalPairQuery;
use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Lotto\Kernel\Participaciones\Domain\EntidadRef;

class ApuestaService
{
    public function __construct(
        private readonly ContadorVentasService $contadores,
        private readonly ParticipacionService $jerarquia = new ParticipacionService,
    ) {}

    /**
     * Calcular total_bs_equivalent usando tasa activa del momento
     */
    public function calcularTotal(float $amountBs, float $amountUsd): float
    {
        $tasaActiva = ExchangeRate::where('is_active', true)->first();

        if (! $tasaActiva) {
            throw new \RuntimeException('No hay tasa activa configurada');
        }

        return $amountBs + ($amountUsd * $tasaActiva->rate);
    }

    /**
     * Obtener la tasa activa actual (null si no existe)
     */
    public function getTasaActiva(): ?float
    {
        $tasa = ExchangeRate::where('is_active', true)->first();

        return $tasa ? $tasa->rate : null;
    }

    /**
     * Validar que el monto cubre el costo mínimo del juego.
     * Lee de juego_limites (nivel banca, moneda='bs') en lugar de juegos.costo_minimo.
     */
    public function validarCostoMinimo(float $totalBsEquivalent, int $juegoId, int $taquillaId): array
    {
        $juego = Juego::find($juegoId);

        if (! $juego) {
            return [
                'valid' => false,
                'message' => 'Juego no encontrado.',
            ];
        }

        // Usar el límite efectivo de la taquilla (herencia jerárquica)
        $limite = $this->getEffectiveLimit($taquillaId, $juegoId, 'bs');

        $costoMinimo = $limite ? $limite->limite_minimo : null;

        if ($costoMinimo === null) {
            return [
                'valid' => true,
                'limite_minimo' => null,
            ];
        }

        if ($totalBsEquivalent < $costoMinimo) {
            return [
                'valid' => false,
                'message' => 'El monto no cubre el costo mínimo del juego.',
                'required_min' => (float) $costoMinimo,
                'current_total' => $totalBsEquivalent,
            ];
        }

        return [
            'valid' => true,
            'limite_minimo' => (float) $costoMinimo,
        ];
    }

    /**
     * Convertir BS a USD equivalente (para mostrar al usuario)
     */
    public function bsToUsd(float $amountBs): float
    {
        $tasaActiva = ExchangeRate::where('is_active', true)->first();

        return $tasaActiva ? $amountBs / $tasaActiva->rate : 0;
    }

    /**
     * Convertir USD a BS equivalente (para cálculo)
     */
    public function usdToBs(float $amountUsd): float
    {
        $tasaActiva = ExchangeRate::where('is_active', true)->first();

        return $tasaActiva ? $amountUsd * $tasaActiva->rate : 0;
    }

    /**
     * Resolver monedas efectivas para una taquilla.
     * Join taquilla → grupo → banca y calcula la intersección.
     * NULL en cualquier nivel = ambas monedas habilitadas (sin restricción).
     *
     * @return array ['bs' => bool, 'usd' => bool]
     */
    public function getEffectiveMonedas(int $taquillaId): array
    {
        $taquilla = Taquilla::with('grupo.banca')->find($taquillaId);

        if (! $taquilla) {
            return ['bs' => true, 'usd' => true];
        }

        $bancaMonedas = $taquilla->grupo?->banca?->monedas_permitidas;
        $grupoMonedas = $taquilla->grupo?->monedas_permitidas;

        return $this->intersectarMonedas($bancaMonedas, $grupoMonedas);
    }

    /**
     * Calcular intersección de monedas entre dos niveles jerárquicos.
     * NULL = ambas habilitadas.
     */
    private function intersectarMonedas(?array $parent, ?array $child): array
    {
        $parentBs = $parent['bs'] ?? true;   // NULL interpretado como true
        $parentUsd = $parent['usd'] ?? true;
        $childBs = $child['bs'] ?? true;
        $childUsd = $child['usd'] ?? true;

        return [
            'bs' => $parentBs && $childBs,
            'usd' => $parentUsd && $childUsd,
        ];
    }

    /**
     * Resolver límite efectivo para un (taquilla, juego, moneda).
     * Cascada: taquilla → grupo → banca → null.
     * Single query usando COALESCE en orden de precedencia.
     */
    /**
     * Revierte los contadores de una apuesta anulada sobre la cadena completa
     * de la taquilla. No depende de que exista un límite ni de su máximo.
     */
    public function revertirContadores(Apuesta $apuesta): void
    {
        // Misma mantención que la venta: la anulación se serializa contra un
        // move del subárbol y decrementa la cadena vigente al commitear.
        $this->bloquearBancaDeVenta((int) $apuesta->taquilla_id);

        $objetivos = $this->objetivosContadores((int) $apuesta->taquilla_id);

        if ($objetivos === []) {
            return;
        }

        $juegoId = (int) $apuesta->juego_id;

        foreach (['bs' => (float) $apuesta->amount_bs, 'usd' => (float) $apuesta->amount_usd] as $moneda => $monto) {
            if ($monto <= 0) {
                continue;
            }

            $montoCentavos = (int) round($monto * 100);

            foreach ($objetivos as $objetivo) {
                $this->contadores->revertir(
                    $objetivo['tipo'],
                    $objetivo['id'],
                    $juegoId,
                    $moneda,
                    $montoCentavos,
                );
            }
        }
    }

    /**
     * R4: la venta valida contra TODOS los niveles con máximo y acumula
     * SIEMPRE en todos los niveles aplicables (haya o no límite).
     */
    private function validarYRegistrarContadores(
        int $taquillaId,
        int $juegoId,
        float $amountBs,
        float $amountUsd,
    ): void {
        $objetivos = $this->objetivosContadores($taquillaId);

        if ($objetivos === []) {
            return;
        }

        foreach (['bs' => $amountBs, 'usd' => $amountUsd] as $moneda => $monto) {
            if ($monto <= 0) {
                continue;
            }

            $montoCentavos = (int) round($monto * 100);

            foreach ($objetivos as $objetivo) {
                $limite = $this->limiteDe(
                    $objetivo['tipo'],
                    $objetivo['id'],
                    $juegoId,
                    $moneda,
                );

                $maximoCentavos = $limite?->limite_maximo !== null
                    ? (int) round((float) $limite->limite_maximo * 100)
                    : null;

                $resultado = $this->contadores->evaluarYRegistrar(
                    $objetivo['tipo'],
                    $objetivo['id'],
                    $juegoId,
                    $moneda,
                    $montoCentavos,
                    $maximoCentavos,
                );

                if (! $resultado->esPermitido()) {
                    throw new \RuntimeException($resultado->motivo);
                }
            }
        }
    }

    /**
     * Cadena completa de contadores de una taquilla (taquilla → agencia →
     * grupo → banca → master → super_master), sin niveles faltantes y con
     * orden determinista para el lock ordering.
     *
     * @return array<int, array{tipo: string, id: int}>
     */
    private function objetivosContadores(int $taquillaId): array
    {
        $ref = new EntidadRef('taquilla', $taquillaId);

        if ($this->jerarquia->entidad($ref) === null) {
            return [];
        }

        $objetivos = [['tipo' => 'taquilla', 'id' => $taquillaId]];

        foreach ($this->jerarquia->ancestros($ref) as $ancestro) {
            $objetivos[] = ['tipo' => $ancestro->tipo, 'id' => $ancestro->id];
        }

        usort($objetivos, fn (array $a, array $b): int => [$a['tipo'], $a['id']] <=> [$b['tipo'], $b['id']]);

        return $objetivos;
    }

    /**
     * Banca actual de una taquilla (taquilla → grupo → banca), con una
     * lectura NORMAL. Debe invocarse FUERA de la transacción de la venta:
     * resuelve qué fila bloquear sin fijar antes el snapshot consistente.
     */
    public function bancaDeTaquilla(int $taquillaId): ?int
    {
        if ($taquillaId <= 0) {
            return null;
        }

        $bancaId = DB::table('taquillas')
            ->join('grupos', 'grupos.id', '=', 'taquillas.grupo_id')
            ->where('taquillas.id', $taquillaId)
            ->value('grupos.banca_id');

        return $bancaId !== null ? (int) $bancaId : null;
    }

    /**
     * Lock de mantenimiento COMPARTIDO de la banca de una taquilla.
     *
     * La PRIMERA sentencia de la transacción debe ser el lock PURO
     * (`select id from bancas where id = ? for share`, sin joins): un join
     * leería grupos/taquillas bajo el snapshot pre-move y la venta
     * commitearía a ancestros viejos aunque espere el lock.
     *
     * Después del lock se recalcula `bancaDeTaquilla()`: es la primera
     * lectura consistente, ya post-lock/post-move. Si la cadena cambió, se
     * lanza una excepción reintentable que maneja el wrapper de venta.
     *
     * @throws BancaDeVentaCambiadaException
     */
    public function bloquearBancaDeVenta(int $taquillaId, ?int $bancaEsperada = null): void
    {
        $esperada = $bancaEsperada ?? $this->bancaDeTaquilla($taquillaId);

        if ($esperada === null) {
            $actual = $this->bancaDeTaquilla($taquillaId);

            if ($actual !== null) {
                throw new BancaDeVentaCambiadaException($taquillaId, null, $actual);
            }

            return;
        }

        $this->bloquearBanca($esperada);

        $actual = $this->bancaDeTaquilla($taquillaId);

        if ($actual !== $esperada) {
            throw new BancaDeVentaCambiadaException($taquillaId, $esperada, $actual);
        }
    }

    /**
     * Ejecuta una operación dentro de una transacción que comienza con el
     * lock puro de la banca de la taquilla y verifica la cadena. Si un move
     * cambió la banca mientras se esperaba el lock, reintenta la transacción
     * completa hasta 3 veces.
     */
    public function conBancaDeVentaBloqueada(int $taquillaId, callable $operacion, int $intentos = 3): mixed
    {
        $intentos = max(1, $intentos);

        for ($intento = 1; ; $intento++) {
            // Lectura normal FUERA de la transacción: en el reintento vuelve
            // a resolver la cadena ya movida.
            $banca = $this->bancaDeTaquilla($taquillaId);

            try {
                return DB::transaction(function () use ($taquillaId, $banca, $operacion): mixed {
                    $this->bloquearBancaDeVenta($taquillaId, $banca);

                    return $operacion();
                });
            } catch (BancaDeVentaCambiadaException $e) {
                if ($intento >= $intentos) {
                    throw $e;
                }
            }
        }
    }

    private function bloquearBanca(int $bancaId): void
    {
        DB::table('bancas')
            ->select('id')
            ->where('id', $bancaId)
            ->sharedLock()
            ->first();
    }

    private function limiteDe(string $tipo, int $entidadId, int $juegoId, string $moneda): ?JuegoLimite
    {
        return JuegoLimite::query()
            ->where('juego_id', $juegoId)
            ->where('entidad_tipo', $tipo)
            ->where('entidad_id', $entidadId)
            ->where('moneda', $moneda)
            ->first();
    }

    public function getEffectiveLimit(int $taquillaId, int $juegoId, string $moneda): ?JuegoLimite
    {
        $ref = new EntidadRef('taquilla', $taquillaId);

        if ($this->jerarquia->entidad($ref) === null) {
            return null;
        }

        $limite = $this->limiteDe('taquilla', $taquillaId, $juegoId, $moneda);

        if ($limite !== null) {
            return $limite;
        }

        foreach ($this->jerarquia->ancestros($ref) as $ancestro) {
            $limite = $this->limiteDe($ancestro->tipo, $ancestro->id, $juegoId, $moneda);

            if ($limite !== null) {
                return $limite;
            }
        }

        return null;
    }

    /**
     * Resolver vigencia efectiva de premios para una taquilla.
     * Cascada: taquilla.vigencia_premios → grupo.vigencia_premios → banca.vigencia_premios → null.
     *
     * @return int|null Días de vigencia. null = nunca expira.
     */
    public function getEffectiveVigencia(int $taquillaId): ?int
    {
        $taquilla = Taquilla::with('grupo.banca')
            ->find($taquillaId);

        if (! $taquilla) {
            return null;
        }

        // COALESCE: taquilla → grupo → banca
        return $taquilla->vigencia_premios
            ?? $taquilla->grupo?->vigencia_premios
            ?? $taquilla->grupo?->banca?->vigencia_premios
            ?? null;
    }

    /**
     * Resolver la ventana de eliminación efectiva (en minutos) para una taquilla.
     * Cascada: taquilla.tiempo_eliminacion → grupo.tiempo_eliminacion → banca.tiempo_eliminacion → 5.
     *
     * @return int Minutos de la ventana. Default del sistema: 5.
     */
    public function getEffectiveTiempoEliminacion(int $taquillaId): int
    {
        $taquilla = Taquilla::with('grupo.banca')
            ->find($taquillaId);

        if (! $taquilla) {
            return 5;
        }

        // COALESCE: taquilla → grupo → banca → default 5
        return $taquilla->tiempo_eliminacion
            ?? $taquilla->grupo?->tiempo_eliminacion
            ?? $taquilla->grupo?->banca?->tiempo_eliminacion
            ?? 5;
    }

    /**
     * Validación unificada de moneda y límites para una apuesta.
     * Llamado dentro de createApuesta() antes de validarCostoMinimo.
     *
     * @return array ['valid' => bool, 'message' => string]
     */
    public function validarMonedaYLimites(int $taquillaId, int $juegoId, float $amountBs, float $amountUsd): array
    {
        // 1. Validar moneda permitida
        $monedas = $this->getEffectiveMonedas($taquillaId);
        $usaBs = $amountBs > 0;
        $usaUsd = $amountUsd > 0;
        $esMixto = $usaBs && $usaUsd;

        if ($esMixto && (! $monedas['bs'] || ! $monedas['usd'])) {
            return [
                'valid' => false,
                'message' => 'Ambas monedas deben estar habilitadas para apuestas mixtas.',
            ];
        }

        if ($usaUsd && ! $monedas['usd']) {
            return [
                'valid' => false,
                'message' => 'Moneda USD no permitida para esta taquilla.',
            ];
        }

        if ($usaBs && ! $monedas['bs']) {
            return [
                'valid' => false,
                'message' => 'Moneda BS no permitida para esta taquilla.',
            ];
        }

        // 2. Validar límites por cada moneda usada
        if ($usaBs) {
            $limiteBs = $this->getEffectiveLimit($taquillaId, $juegoId, 'bs');
            $result = $this->validarContraLimite($limiteBs, $amountBs, 'BS');
            if (! $result['valid']) {
                return $result;
            }
        }

        if ($usaUsd) {
            $limiteUsd = $this->getEffectiveLimit($taquillaId, $juegoId, 'usd');
            $result = $this->validarContraLimite($limiteUsd, $amountUsd, 'USD');
            if (! $result['valid']) {
                return $result;
            }
        }

        return ['valid' => true, 'message' => ''];
    }

    /**
     * Validar un monto contra los límites mínimo y máximo de un JuegoLimite.
     */
    private function validarContraLimite(?JuegoLimite $limite, float $monto, string $monedaLabel): array
    {
        if (! $limite) {
            return ['valid' => true, 'message' => ''];
        }

        if ($limite->limite_maximo !== null && $monto > $limite->limite_maximo) {
            return [
                'valid' => false,
                'message' => "El monto excede el límite máximo de {$limite->limite_maximo} {$monedaLabel}.",
            ];
        }

        if ($limite->limite_minimo !== null && $monto < $limite->limite_minimo) {
            return [
                'valid' => false,
                'message' => "El monto está por debajo del límite mínimo de {$limite->limite_minimo} {$monedaLabel}.",
            ];
        }

        return ['valid' => true, 'message' => ''];
    }

    /**
     * Obtener el siguiente sorteo según horarios del juego
     */
    public function getNextDrawTime(int $juegoId): string
    {
        $horarios = JuegoHorario::where('juego_id', $juegoId)
            ->where('active', true)
            ->orderBy('hora')
            ->pluck('hora');

        if ($horarios->isEmpty()) {
            return now()->addHours(2)->format('Y-m-d H:i:s');
        }

        $now = now();
        foreach ($horarios as $hora) {
            $drawTime = $now->copy()->setTimeFromTimeString($hora);
            if ($drawTime->isFuture()) {
                return $drawTime->format('Y-m-d H:i:s');
            }
        }

        return $now->copy()->addDay()->setTimeFromTimeString($horarios->first())->format('Y-m-d H:i:s');
    }

    /**
     * Obtener resumen estadístico de apuestas
     */
    public function obtenerResumen($query): array
    {
        $totalBs = $query->sum('amount_bs') ?: 0;
        $totalUsd = $query->sum('amount_usd') ?: 0;
        $totalBetAmount = $query->sum('total_bs_equivalent') ?: 0;

        $pendingCount = (clone $query)->where('estado', 'pendiente')->count();
        $pagadaCount = (clone $query)->where('estado', 'pagada')->count();
        $anuladaCount = (clone $query)->where('estado', 'anulada')->count();

        return [
            'total_bs' => round($totalBs, 2),
            'total_usd' => round($totalUsd, 2),
            'total_bet_amount_bs' => round($totalBetAmount, 2),
            'pending_count' => $pendingCount,
            'pagada_count' => $pagadaCount,
            'anulada_count' => $anuladaCount,
        ];
    }

    /**
     * Crear una apuesta individual (reutilizable desde ApuestaController y TicketController)
     */
    public function createApuesta(array $data, int $taquillaId, int $userId, ?int $ticketId = null): Apuesta
    {
        $tasaActiva = ExchangeRate::where('is_active', true)->first();

        if (! $tasaActiva) {
            throw new \RuntimeException('No hay tasa de cambio activa configurada. Contacte al administrador.');
        }

        $amountBs = (float) ($data['amount_bs'] ?? 0);
        $amountUsd = (float) ($data['amount_usd'] ?? 0);
        $totalBsEquivalent = $amountBs + ($amountUsd * $tasaActiva->rate);

        // Validar moneda permitida y límites efectivos antes de costo mínimo
        $validacionMoneda = $this->validarMonedaYLimites($taquillaId, $data['juego_id'], $amountBs, $amountUsd);

        if (! $validacionMoneda['valid']) {
            throw new \RuntimeException($validacionMoneda['message']);
        }

        $validacion = $this->validarCostoMinimo($totalBsEquivalent, $data['juego_id'], $taquillaId);

        if (! $validacion['valid']) {
            throw new \RuntimeException($validacion['message'].' (Monto actual: '.round($totalBsEquivalent, 2).' Bs)');
        }

        $combinacion = $data['combinacion'] ?? [];
        if (is_string($combinacion)) {
            $combinacion = json_decode($combinacion, true) ?? [];
        }
        $combinacion = is_array($combinacion) ? $combinacion : [];

        // La clave `una` se normaliza a `uña` en la entrada: la taquilla puede
        // enviar cualquiera de las dos grafías y la combinación se persiste en
        // el vocabulario canónico.
        if (($combinacion['tipo'] ?? null) === 'una') {
            $combinacion['tipo'] = 'uña';
        }

        $data['combinacion'] = $combinacion;

        $juego = Juego::find($data['juego_id']);

        // REQ7: no se vende un juego inactivo ni sin plugin activo (sin
        // fuente oficial con multiplicadores). El plugin inactivo (p. ej.
        // la-ricachona) devuelve null en getPlugin.
        $plugin = $juego ? app(JuegoPluginManager::class)->getPlugin($juego) : null;
        if (! $juego || ! $juego->active || ! $plugin) {
            throw new \RuntimeException('Este juego no está disponible para la venta.');
        }

        // Validar la combinación contra las opciones específicas del juego
        $opciones = JuegoOpcion::where('juego_id', $juego->id)
            ->orderBy('numero')
            ->get()
            ->toArray();

        if (empty($opciones)) {
            $opciones = $plugin->obtenerOpciones();
        }

        // D1: el plugin es dueño del vocabulario vendible y aplica el
        // whitelist con el catálogo vigente de premios (modalidades + producto
        // base). Ya no hay guard de `modalidadDeclarada` aquí.
        if (! $plugin->validarApuesta($data, $opciones, $juego->config['premios'] ?? null)) {
            $labels = array_column($opciones, 'label');
            throw new \RuntimeException(
                $labels === []
                    ? 'La combinación seleccionada no es válida para este juego.'
                    : 'Animal no válido para este juego. Animales permitidos: '.implode(', ', $labels)
            );
        }

        $esMultiSorteo = $this->esMultiSorteo($combinacion);
        $sorteoHora = $data['sorteo_hora'] ?? null;

        if ($esMultiSorteo) {
            // La tripleta es una jugada de día: no se ata a un sorteo
            // específico. Se exige que queden al menos 3 sorteos futuros para
            // que la combinación sea posible.
            if ($this->sorteosFuturos($juego, now()) < 3) {
                throw new \RuntimeException('La tripleta requiere al menos 3 sorteos futuros del día.');
            }

            $sorteoHora = now();
        } elseif ($sorteoHora) {
            $sorteoHora = Carbon::parse($sorteoHora);
            if ($sorteoHora->isPast()) {
                // D3 (REQ-BK-01): un sorteo ya pasado se RECHAZA; nunca se
                // salta al siguiente sorteo futuro. El catch de \RuntimeException
                // en TicketController/ApuestaController lo surfacea como 422.
                throw new \RuntimeException('El sorteo seleccionado ya pasó. Seleccione un horario futuro.');
            }
        } else {
            $sorteoHora = Carbon::parse($this->getNextDrawTime($data['juego_id']));
        }

        // El contador y la venta comparten transacción: si la apuesta no se
        // persiste, el acumulado tampoco se incrementa.
        $operacion = function () use (
            $taquillaId,
            $data,
            $amountBs,
            $amountUsd,
            $totalBsEquivalent,
            $tasaActiva,
            $userId,
            $ticketId,
            $combinacion,
            $juego,
            $sorteoHora,
        ): Apuesta {
            $this->validarYRegistrarContadores(
                $taquillaId,
                (int) $data['juego_id'],
                $amountBs,
                $amountUsd,
            );

            $apuestaData = [
                'taquilla_id' => $taquillaId,
                'juego_id' => $data['juego_id'],
                'combinacion' => $combinacion,
                'amount_bs' => $amountBs,
                'amount_usd' => $amountUsd,
                'exchange_rate_applied' => $tasaActiva->rate,
                'total_bs_equivalent' => $totalBsEquivalent,
                'estado' => 'pendiente',
                'fecha_hora' => now(),
                'sorteo_hora' => $sorteoHora->format('Y-m-d H:i:s'),
            ];

            if ($ticketId) {
                $apuestaData['ticket_id'] = $ticketId;
            }

            $apuesta = Apuesta::create($apuestaData);

            // S2/D4: snapshot de premios por apuesta (sin retroactividad). Se
            // persiste `config.premios` VIGENTE al vender; una edición posterior
            // no altera esta apuesta. null = legacy → fallback config actual.
            DetalleApuesta::create([
                'apuesta_id' => $apuesta->id,
                'combinacion' => $combinacion,
                'monto' => $totalBsEquivalent,
                'premio_ganado' => null,
                'premio_ganado_usd' => null,
                'premios_snapshot' => $juego->config['premios'] ?? null,
            ]);

            // Crear pago
            $moneda = $amountBs > 0 && $amountUsd > 0 ? 'mixto' : ($amountUsd > 0 ? 'usd' : 'bs');

            Pago::create([
                'taquilla_id' => $taquillaId,
                'apuesta_id' => $apuesta->id,
                'amount_bs' => $amountBs,
                'amount_usd' => $amountUsd,
                'exchange_rate_applied' => $tasaActiva->rate,
                'tipo' => 'ingreso',
                'moneda' => $moneda,
                'metodo_pago' => Pago::resolverMetodoPago($data['metodo_pago'] ?? null, $moneda, $amountUsd),
                'concepto' => 'Compra de ticket',
                'created_by' => $userId,
            ]);

            return $apuesta;
        };

        // Dentro de una transacción externa (p. ej. el ticket) el dueño ya
        // tomó el lock de la banca al inicio: se repite/verifica dentro del
        // savepoint, sin wrapper de reintentos.
        if (DB::transactionLevel() > 0) {
            // La banca se resuelve ANTES de abrir el savepoint para que el
            // lock puro sea la primera sentencia de la transacción de venta.
            $banca = $this->bancaDeTaquilla($taquillaId);

            return DB::transaction(function () use ($taquillaId, $banca, $operacion): Apuesta {
                $this->bloquearBancaDeVenta($taquillaId, $banca);

                return $operacion();
            });
        }

        return $this->conBancaDeVentaBloqueada($taquillaId, $operacion);
    }

    /**
     * ¿La combinación es una jugada multi-sorteo (tripleta)?
     *
     * Acepta array o el JSON crudo de filas legacy: el cast del modelo no
     * siempre está aplicado cuando la apuesta viene de un query parcial.
     */
    private function esMultiSorteo(array|string|null $combinacion): bool
    {
        if (is_string($combinacion)) {
            $combinacion = json_decode($combinacion, true) ?? [];
        }

        if (! is_array($combinacion)) {
            return false;
        }

        $selecciones = $combinacion['selecciones'] ?? [];

        return count($selecciones) >= 3
            && (($combinacion['modalidad'] ?? 'tripleta') === 'tripleta');
    }

    /**
     * Sorteos futuros del juego a partir de una hora (para validar que una
     * tripleta tenga al menos 3 extracciones posibles en el día).
     */
    private function sorteosFuturos(Juego $juego, Carbon $desde): int
    {
        return $juego->horarios()
            ->where('hora', '>', $desde->format('H:i'))
            ->count();
    }

    /**
     * Normaliza una hora de resultado/venta a `H:i:s`. Los feeds usan tanto
     * "HH:MM" como "hh:mm AM/PM"; Carbon/DateTime también se aceptan.
     */
    private function horaNormalizada(mixed $hora): ?string
    {
        if ($hora instanceof \DateTimeInterface) {
            return $hora->format('H:i:s');
        }

        $hora = trim((string) $hora);

        if ($hora === '') {
            return null;
        }

        try {
            if (preg_match('/AM|PM/i', $hora)) {
                return Carbon::createFromFormat('h:i A', $hora)->format('H:i:s');
            }

            return Carbon::parse($hora)->format('H:i:s');
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Última extracción del día para un juego/fecha. Prefiere `juego_horarios`
     * (fuente de la ventana) y cae al máximo resultado si no hay horarios.
     */
    private function ultimaHoraDelDia(Juego $juego, string $fecha): ?string
    {
        $hora = $juego->horarios()->where('active', true)->max('hora');

        if ($hora) {
            return $this->horaNormalizada($hora);
        }

        $max = Resultado::where('juego_id', $juego->id)
            ->whereDate('fecha_sorteo', $fecha)
            ->max('hora_sorteo');

        return $max ? $this->horaNormalizada($max) : null;
    }

    private function mismaHora(mixed $a, ?string $b): bool
    {
        $a = $this->horaNormalizada($a);

        return $a !== null && $b !== null && $a === $b;
    }

    // ============================================
    // Phase 4: Report Aggregation Methods
    // ============================================

    /**
     * Ventas totales agrupadas por banca.
     * Recibe query pre-escalado por jerarquía y filtros desde el controlador.
     *
     * Columnas: Banca, Venta, Premio, Porcentaje, Utilidad, Participación, Total
     */
    public function ventasTotales($query, array $filters): array
    {
        // Determinar nivel de agrupación: banca (default), grupo, taquilla, agencia
        $nivel = $filters['nivel'] ?? 'banca';

        // Clonar para no afectar el query original
        $base = (clone $query)
            ->join('taquillas', 'apuestas.taquilla_id', '=', 'taquillas.id')
            ->join('grupos', 'taquillas.grupo_id', '=', 'grupos.id')
            ->join('bancas', 'grupos.banca_id', '=', 'bancas.id')
            ->leftJoin('detalle_apuestas', 'apuestas.id', '=', 'detalle_apuestas.apuesta_id')
            ->where('apuestas.estado', '!=', 'anulada');

        // Nivel agencia: agrupar por LOCAL (tabla agencias), passthrough
        // entre grupo y taquilla (join taquillas→agencias→grupos→bancas)
        if ($nivel === 'agencia') {
            $base->join('agencias', 'taquillas.agencia_id', '=', 'agencias.id');
        }

        // Filtro por tipo de juego (slug)
        if (! empty($filters['tipo_juego'])) {
            $base->join('juegos', 'apuestas.juego_id', '=', 'juegos.id')
                ->where('juegos.slug', $filters['tipo_juego']);
        }

        // Filtro por moneda
        if (! empty($filters['moneda'])) {
            $base->where(function ($q) use ($filters) {
                match ($filters['moneda']) {
                    'bs' => $q->where('apuestas.amount_bs', '>', 0)->where('apuestas.amount_usd', 0),
                    'usd' => $q->where('apuestas.amount_usd', '>', 0)->where('apuestas.amount_bs', 0),
                    'mixto' => $q->where('apuestas.amount_bs', '>', 0)->where('apuestas.amount_usd', '>', 0),
                    default => null,
                };
            });
        }

        // Configurar groupBy y label según nivel
        $groupCols = match ($nivel) {
            'agencia' => ['agencias.id', 'agencias.name'],
            'taquilla' => ['taquillas.id', 'taquillas.name'],
            'grupo' => ['grupos.id', 'grupos.name'],
            default => ['bancas.id', 'bancas.name'], // 'banca' o cualquier otro
        };

        $labelCol = match ($nivel) {
            'agencia' => 'agencias.name',
            'taquilla' => 'taquillas.name',
            'grupo' => 'grupos.name',
            default => 'bancas.name',
        };

        // Columna de id de la entidad: necesaria para unir la comisión
        // por entidad (S5, D9) sin cambiar la agrupación existente.
        $idCol = match ($nivel) {
            'agencia' => 'agencias.id',
            'taquilla' => 'taquillas.id',
            'grupo' => 'grupos.id',
            default => 'bancas.id',
        };

        $filas = $base
            ->groupBy(...$groupCols)
            ->selectRaw("
                {$labelCol} as {$this->alias('Entidad')},
                {$idCol} as {$this->alias('EntidadId')},
                SUM(apuestas.total_bs_equivalent) as {$this->alias('Venta')},
                COALESCE(SUM(detalle_apuestas.premio_ganado), 0) as {$this->alias('Premio')},
                COUNT(DISTINCT apuestas.id) as {$this->alias('Total')}
            ")
            ->get();

        $totalVenta = $filas->sum('Venta');

        return $filas->map(function ($fila) use ($totalVenta) {
            $venta = (float) $fila->Venta;
            $premio = (float) $fila->Premio;
            $porcentaje = $venta > 0 ? round(($premio / $venta) * 100, 2) : 0;
            $utilidad = $venta - $premio;
            $participacion = $totalVenta > 0 ? round(($venta / $totalVenta) * 100, 2) : 0;

            return [
                'Entidad' => $fila->Entidad,
                'Venta' => $venta,
                'Premio' => $premio,
                'Porcentaje' => $porcentaje,
                'Utilidad' => $utilidad,
                'Participación' => $participacion,
                'Total' => (int) $fila->Total,
            ];
        })->values()->toArray();
    }

    /**
     * Relación de tickets con columnas computadas.
     * Recibe query de tickets pre-escalado desde el controlador.
     *
     * @return LengthAwarePaginator
     */
    public function relacionTickets($query, array $filters, int $perPage = 50)
    {
        $tickets = (clone $query)
            // withTrashed: un ticket histórico conserva los labels local/máquina
            // aunque la taquilla o el local hayan sido soft-deleted (cascada FIX)
            ->with([
                'taquilla' => fn ($q) => $q->withTrashed(),
                'taquilla.agencia' => fn ($q) => $q->withTrashed(),
                'apuestas',
            ])
            ->withCount('apuestas as jugadas_count')
            ->orderBy('created_at', 'desc')
            ->paginate($perPage);

        // Enriquecer cada ticket con columnas computadas
        $tickets->through(function ($ticket) {
            $apuestas = $ticket->apuestas;

            // Sorteos: conteo DISTINCT de sorteo_hora entre las apuestas del ticket
            $sorteosDistintos = $apuestas->pluck('sorteo_hora')
                ->map(fn ($h) => $h instanceof Carbon ? $h->toDateString() : (string) $h)
                ->unique()
                ->count();

            // Tipo de moneda
            $tieneBs = $apuestas->sum('amount_bs') > 0;
            $tieneUsd = $apuestas->sum('amount_usd') > 0;
            $tipo = $tieneBs && $tieneUsd ? 'Mixto' : ($tieneUsd ? 'USD' : 'BS');

            // Usuario: obtener del pago de la primera apuesta
            $usuario = null;
            $primeraApuesta = $apuestas->first();
            if ($primeraApuesta) {
                $pago = Pago::where('apuesta_id', $primeraApuesta->id)->first();
                if ($pago && $pago->created_by) {
                    $usuario = User::find($pago->created_by)?->name ?? null;
                }
            }

            $ticket->Ticket_N = $ticket->ticket_code;
            $ticket->Agencia = $ticket->taquilla?->agencia?->name;
            $ticket->Taquilla = $ticket->taquilla?->name;
            $ticket->Usuario = $usuario;
            $ticket->Fecha = $ticket->created_at?->format('Y-m-d');
            $ticket->Monto = (float) ($ticket->total_bs + $ticket->total_usd);
            $ticket->Premio = (float) ($ticket->premio_total_bs + $ticket->premio_total_usd);
            $ticket->Sorteos = $sorteosDistintos;
            $ticket->Jugadas = (int) $ticket->jugadas_count;
            $ticket->Tipo = $tipo;

            return $ticket;
        });

        return $tickets;
    }

    /**
     * Cuadre de caja por entidad.
     * Recibe query de apuestas pre-escalado desde el controlador.
     *
     * Ventas y vencidos se agregan en un solo query agrupado por nivel;
     * pagos (egreso/devolucion) se consultan por separado acotados por las
     * taquillas del alcance para evitar la multiplicación de filas por join.
     *
     * Columnas: Entidad, Venta, Pagados, Devoluciones, Vencidos, Efectivo,
     * PesoVenta (%), Participacion (%). PesoVenta y Participacion son ambas
     * el peso de la venta de la entidad sobre las ventas totales visibles.
     *
     * @return array { data: array, totales: array }
     */
    public function cuadreCaja($query, array $filters): array
    {
        // Nivel de agrupación: banca (default), grupo, agencia (locals), taquilla (máquinas)
        $nivel = $filters['nivel'] ?? 'banca';

        $groupCols = match ($nivel) {
            'agencia' => ['agencias.id', 'agencias.name'],
            'taquilla' => ['taquillas.id', 'taquillas.name'],
            'grupo' => ['grupos.id', 'grupos.name'],
            default => ['bancas.id', 'bancas.name'],
        };

        $labelCol = match ($nivel) {
            'agencia' => 'agencias.name',
            'taquilla' => 'taquillas.name',
            'grupo' => 'grupos.name',
            default => 'bancas.name',
        };

        // Columna de monto según filtro de moneda
        $sumColumn = match ($filters['moneda'] ?? null) {
            'bs' => 'apuestas.amount_bs',
            'usd' => 'apuestas.amount_usd',
            default => 'apuestas.total_bs_equivalent',
        };

        // Columna de id de la entidad: necesaria para unir la comisión
        // por entidad (S5, D9) sin cambiar la agrupación existente.
        $idCol = match ($nivel) {
            'agencia' => 'agencias.id',
            'taquilla' => 'taquillas.id',
            'grupo' => 'grupos.id',
            default => 'bancas.id',
        };

        // 1. Ventas + Vencidos: un query agrupado por nivel (excluye anuladas)
        $base = (clone $query)
            ->join('taquillas', 'apuestas.taquilla_id', '=', 'taquillas.id')
            ->join('grupos', 'taquillas.grupo_id', '=', 'grupos.id')
            ->join('bancas', 'grupos.banca_id', '=', 'bancas.id')
            ->where('apuestas.estado', '!=', 'anulada');

        // Nivel agencia: agrupar por LOCAL (tabla agencias); las máquinas sin
        // local asignado (agencia_id null) quedan fuera de este nivel
        if ($nivel === 'agencia') {
            $base->join('agencias', 'taquillas.agencia_id', '=', 'agencias.id');
        }

        // Filtro por tipo de juego (slug)
        if (! empty($filters['tipo_juego'])) {
            $base->join('juegos', 'apuestas.juego_id', '=', 'juegos.id')
                ->where('juegos.slug', $filters['tipo_juego']);
        }

        // Filtro por moneda (precedente ventasTotales)
        if (! empty($filters['moneda'])) {
            $base->where(function ($q) use ($filters) {
                match ($filters['moneda']) {
                    'bs' => $q->where('apuestas.amount_bs', '>', 0)->where('apuestas.amount_usd', 0),
                    'usd' => $q->where('apuestas.amount_usd', '>', 0)->where('apuestas.amount_bs', 0),
                    'mixto' => $q->where('apuestas.amount_bs', '>', 0)->where('apuestas.amount_usd', '>', 0),
                    default => null,
                };
            });
        }

        $filas = $base
            ->groupBy(...$groupCols)
            ->selectRaw("
                {$labelCol} as {$this->alias('Entidad')},
                {$idCol} as {$this->alias('EntidadId')},
                SUM(CASE WHEN apuestas.estado != 'anulada' THEN {$sumColumn} ELSE 0 END) as {$this->alias('Venta')},
                SUM(CASE WHEN apuestas.estado = 'vencido' THEN {$sumColumn} ELSE 0 END) as {$this->alias('Vencidos')}
            ")
            ->get()
            ->keyBy('Entidad');

        // 2. Pagados (egreso) y Devoluciones: queries separados sobre pagos,
        // acotados por las taquillas del alcance jerárquico
        $taquillaIds = (clone $query)->distinct()->pluck('apuestas.taquilla_id');
        $desde = $filters['fecha_desde'] ?? null;
        $hasta = $filters['fecha_hasta'] ?? null;
        $moneda = $filters['moneda'] ?? null;

        $egresos = $this->pagosCuadrePorNivel($taquillaIds, $desde, $hasta, 'egreso', $moneda, $groupCols, $labelCol);
        $devoluciones = $this->pagosCuadrePorNivel($taquillaIds, $desde, $hasta, 'devolucion', $moneda, $groupCols, $labelCol);

        // 3. Merge en PHP: filas por entidad con todas las columnas.
        // Se incluyen entidades con pagos aunque no tengan ventas en el rango.
        $rows = [];
        $entidades = $filas->keys()
            ->merge($egresos->keys())
            ->merge($devoluciones->keys())
            ->unique()
            ->values();

        foreach ($entidades as $entidad) {
            $venta = (float) ($filas[$entidad]->Venta ?? 0);
            $vencidos = (float) ($filas[$entidad]->Vencidos ?? 0);
            $pagados = (float) ($egresos[$entidad] ?? 0);
            $devolucionesTotal = (float) ($devoluciones[$entidad] ?? 0);

            $rows[$entidad] = [
                'Entidad' => $entidad,
                'Venta' => $venta,
                'Pagados' => $pagados,
                'Devoluciones' => $devolucionesTotal,
                'Vencidos' => $vencidos,
                'Efectivo' => $venta - $pagados - $devolucionesTotal - $vencidos,
            ];
        }

        // 4. PesoVenta y Participacion: ambas = peso de la venta sobre el total
        $totalVenta = array_sum(array_column($rows, 'Venta'));

        foreach ($rows as $entidad => $row) {
            $peso = $totalVenta > 0 ? round(($row['Venta'] / $totalVenta) * 100, 2) : 0;
            $rows[$entidad]['PesoVenta'] = $peso;
            $rows[$entidad]['Participacion'] = $peso;
        }

        // 5. Totales: suma de cada columna sobre todas las filas visibles
        $totales = [
            'Venta' => round($totalVenta, 2),
            'Pagados' => round(array_sum(array_column($rows, 'Pagados')), 2),
            'Devoluciones' => round(array_sum(array_column($rows, 'Devoluciones')), 2),
            'Vencidos' => round(array_sum(array_column($rows, 'Vencidos')), 2),
            'Efectivo' => round(array_sum(array_column($rows, 'Efectivo')), 2),
            'PesoVenta' => round(array_sum(array_column($rows, 'PesoVenta')), 2),
            'Participacion' => round(array_sum(array_column($rows, 'Participacion')), 2),
        ];

        return [
            'data' => array_values($rows),
            'totales' => $totales,
        ];
    }

    /**
     * Suma de pagos por tipo y nivel de agrupación, acotada por taquillas.
     *
     * @return Collection<string, string|float>
     */
    private function pagosCuadrePorNivel($taquillaIds, ?string $desde, ?string $hasta, string $tipo, ?string $moneda, array $groupCols, string $labelCol): Collection
    {
        $sumExpr = match ($moneda) {
            'bs' => 'SUM(pagos.amount_bs)',
            'usd' => 'SUM(pagos.amount_usd)',
            default => 'SUM(pagos.amount_bs + (pagos.amount_usd * COALESCE(pagos.exchange_rate_applied, 0)))',
        };

        $query = Pago::whereIn('pagos.taquilla_id', $taquillaIds)
            ->where('pagos.tipo', $tipo)
            ->join('taquillas', 'pagos.taquilla_id', '=', 'taquillas.id')
            ->join('grupos', 'taquillas.grupo_id', '=', 'grupos.id')
            ->join('bancas', 'grupos.banca_id', '=', 'bancas.id');

        // Nivel agencia: los pagos también se agrupan por local
        if (in_array('agencias.id', $groupCols, true)) {
            $query->join('agencias', 'taquillas.agencia_id', '=', 'agencias.id');
        }

        if ($desde) {
            $query->whereDate('pagos.created_at', '>=', $desde);
        }
        if ($hasta) {
            $query->whereDate('pagos.created_at', '<=', $hasta);
        }

        // Exclusión de pares de reversión (D10): una devolución cuya venta
        // está anulada/soft-deleted dentro de la misma ventana no se resta
        // dos veces. `egreso` no se toca.
        if ($tipo === 'devolucion') {
            ReversalPairQuery::aplicar($query, $desde, $hasta);
        }

        return $query
            ->groupBy(...$groupCols)
            ->selectRaw("{$labelCol} as {$this->alias('Entidad')}, {$sumExpr} as {$this->alias('Total')}")
            ->pluck('Total', 'Entidad');
    }

    /**
     * Alias de columna entrecomillado según el motor: PostgreSQL pliega a
     * minúsculas los identificadores sin comillas (`Entidad` volvería como
     * `entidad`) y MySQL los conserva tal cual.
     */
    private function alias(string $nombre): string
    {
        return DB::connection()->getQueryGrammar()->wrap($nombre);
    }

    // ============================================
    // Phase 5: Time-Series Data for Charts
    // ============================================

    /**
     * Datos de series temporales diarias para gráficos de rendimiento.
     * Recibe query de apuestas pre-escalado desde el controlador.
     * Retorna 6 series: ventas, premios, pagados, vencidos, devolucion, saldo.
     *
     * @return array { labels: string[], series: { ventas: float[], premios: float[], pagados: float[], vencidos: float[], devolucion: float[], saldo: float[] } }
     */
    public function timeSeriesData($query, array $filters): array
    {
        $desde = $filters['fecha_desde'] ?? null;
        $hasta = $filters['fecha_hasta'] ?? null;

        // Default: últimos 30 días si no se especifica rango
        if (! $desde) {
            $desde = now()->subDays(30)->toDateString();
        }
        if (! $hasta) {
            $hasta = now()->toDateString();
        }

        // Generar todos los días del rango
        $period = CarbonPeriod::create($desde, $hasta);
        $labels = [];
        foreach ($period as $date) {
            $labels[] = $date->toDateString();
        }

        // Inicializar buckets diarios en cero
        $buckets = [];
        foreach ($labels as $label) {
            $buckets[$label] = [
                'ventas' => 0.0,
                'premios' => 0.0,
                'pagados' => 0.0,
                'vencidos' => 0.0,
                'devolucion' => 0.0,
            ];
        }

        // 1. Ventas: SUM de apuestas no anuladas agrupadas por DATE(fecha_hora)
        $ventas = (clone $query)
            ->where('apuestas.estado', '!=', 'anulada')
            ->whereDate('apuestas.fecha_hora', '>=', $desde)
            ->whereDate('apuestas.fecha_hora', '<=', $hasta)
            ->groupBy(\DB::raw('DATE(apuestas.fecha_hora)'))
            ->selectRaw('DATE(apuestas.fecha_hora) as fecha, SUM(apuestas.total_bs_equivalent) as total')
            ->pluck('total', 'fecha');

        foreach ($ventas as $fecha => $total) {
            if (isset($buckets[$fecha])) {
                $buckets[$fecha]['ventas'] = (float) $total;
            }
        }

        // 2. Premios: SUM de premio_ganado de detalle_apuestas
        $premios = (clone $query)
            ->join('detalle_apuestas', 'apuestas.id', '=', 'detalle_apuestas.apuesta_id')
            ->where('apuestas.estado', '!=', 'anulada')
            ->whereDate('apuestas.fecha_hora', '>=', $desde)
            ->whereDate('apuestas.fecha_hora', '<=', $hasta)
            ->groupBy(\DB::raw('DATE(apuestas.fecha_hora)'))
            ->selectRaw('DATE(apuestas.fecha_hora) as fecha, COALESCE(SUM(detalle_apuestas.premio_ganado), 0) as total')
            ->pluck('total', 'fecha');

        foreach ($premios as $fecha => $total) {
            if (isset($buckets[$fecha])) {
                $buckets[$fecha]['premios'] = (float) $total;
            }
        }

        // 3. Pagados: SUM de pagos tipo='egreso' agrupados por DATE(created_at)
        // Obtener las taquilla_ids del query para filtrar pagos del mismo alcance jerárquico
        $taquillaIds = (clone $query)->distinct()->pluck('apuestas.taquilla_id');

        $pagos = Pago::whereIn('taquilla_id', $taquillaIds)
            ->where('tipo', 'egreso')
            ->whereDate('created_at', '>=', $desde)
            ->whereDate('created_at', '<=', $hasta)
            ->groupBy(\DB::raw('DATE(created_at)'))
            ->selectRaw('DATE(created_at) as fecha, SUM(amount_bs + (amount_usd * COALESCE(exchange_rate_applied, 0))) as total')
            ->pluck('total', 'fecha');

        foreach ($pagos as $fecha => $total) {
            if (isset($buckets[$fecha])) {
                $buckets[$fecha]['pagados'] = (float) $total;
            }
        }

        // 4. Vencidos: SUM de apuestas estado='vencido' agrupadas por DATE(fecha_hora)
        $vencidos = (clone $query)
            ->where('apuestas.estado', 'vencido')
            ->whereDate('apuestas.fecha_hora', '>=', $desde)
            ->whereDate('apuestas.fecha_hora', '<=', $hasta)
            ->groupBy(\DB::raw('DATE(apuestas.fecha_hora)'))
            ->selectRaw('DATE(apuestas.fecha_hora) as fecha, SUM(apuestas.total_bs_equivalent) as total')
            ->pluck('total', 'fecha');

        foreach ($vencidos as $fecha => $total) {
            if (isset($buckets[$fecha])) {
                $buckets[$fecha]['vencidos'] = (float) $total;
            }
        }

        // 5. Devolución: SUM de pagos tipo='devolucion' agrupados por DATE(created_at).
        // Se excluyen los pares de reversión (D10): devolución de una venta
        // anulada/soft-deleted cuya fecha_hora cae dentro de la misma ventana.
        $devolucionesQuery = Pago::whereIn('taquilla_id', $taquillaIds)
            ->where('tipo', 'devolucion')
            ->whereDate('created_at', '>=', $desde)
            ->whereDate('created_at', '<=', $hasta);

        ReversalPairQuery::aplicar($devolucionesQuery, $desde, $hasta);

        $devoluciones = $devolucionesQuery
            ->groupBy(\DB::raw('DATE(created_at)'))
            ->selectRaw('DATE(created_at) as fecha, SUM(amount_bs + (amount_usd * COALESCE(exchange_rate_applied, 0))) as total')
            ->pluck('total', 'fecha');

        foreach ($devoluciones as $fecha => $total) {
            if (isset($buckets[$fecha])) {
                $buckets[$fecha]['devolucion'] = (float) $total;
            }
        }

        // 6. Construir arreglo final: Saldo = Ventas - (Premios + Pagados + Devolución)
        $series = [
            'ventas' => [],
            'premios' => [],
            'pagados' => [],
            'vencidos' => [],
            'devolucion' => [],
            'saldo' => [],
        ];

        foreach ($labels as $fecha) {
            $b = $buckets[$fecha];
            $saldo = $b['ventas'] - ($b['premios'] + $b['pagados'] + $b['devolucion']);
            $series['ventas'][] = round($b['ventas'], 2);
            $series['premios'][] = round($b['premios'], 2);
            $series['pagados'][] = round($b['pagados'], 2);
            $series['vencidos'][] = round($b['vencidos'], 2);
            $series['devolucion'][] = round($b['devolucion'], 2);
            $series['saldo'][] = round($saldo, 2);
        }

        return [
            'labels' => $labels,
            'series' => $series,
        ];
    }

    /**
     * Settlement de jugadas multi-sorteo (tripleta). Se evalúa contra todos
     * los resultados elegibles del juego/día; gana solo con las 3 figuras en
     * sorteos distintos. La última extracción del día marca las pendientes
     * como perdidas. Idempotente por `resultado_id` (la query solo toma
     * pendientes sin resultado).
     */
    private function verificarMultiSorteo(Resultado $resultado): int
    {
        $juego = $resultado->juego;
        $manager = app(JuegoPluginManager::class);

        if (! $juego || ! $manager->soportaMultiSorteo($juego)) {
            return 0;
        }

        $fecha = $resultado->fecha_sorteo->toDateString();
        $ultimaHora = $this->ultimaHoraDelDia($juego, $fecha);
        $esUltima = $this->mismaHora($resultado->hora_sorteo, $ultimaHora);

        $apuestas = Apuesta::with(['ticket', 'detalles'])
            ->where('juego_id', $juego->id)
            ->where('estado', 'pendiente')
            ->whereNull('resultado_id')
            ->whereDate('sorteo_hora', $fecha)
            ->get()
            ->filter(fn (Apuesta $a) => $this->esMultiSorteo($a->combinacion ?? []));

        if ($apuestas->isEmpty()) {
            return 0;
        }

        $resultadosDelDia = Resultado::where('juego_id', $juego->id)
            ->whereDate('fecha_sorteo', $fecha)
            ->orderBy('hora_sorteo')
            ->get()
            ->map(fn (Resultado $r) => [
                'id' => $r->id,
                'hora_sorteo' => $r->hora_sorteo,
                'numeros_ganadores' => $r->numeros_ganadores,
            ])
            ->values()
            ->all();

        $ganadoras = 0;
        $ticketPremios = [];
        $ticketsGanadores = [];

        foreach ($apuestas as $apuesta) {
            $combinacion = $apuesta->combinacion;
            if (is_string($combinacion)) {
                $combinacion = json_decode($combinacion, true) ?? [];
            }
            $combinacion = is_array($combinacion) ? $combinacion : [];

            $horaVenta = $this->horaNormalizada($apuesta->sorteo_hora);

            $elegibles = array_values(array_filter(
                $resultadosDelDia,
                fn (array $r) => $horaVenta !== null
                    && $this->horaNormalizada($r['hora_sorteo']) >= $horaVenta
            ));

            $acierto = $manager->evaluarMultiSorteo(
                $juego,
                ['combinacion' => $combinacion],
                $elegibles
            );

            if ($acierto['coincide'] ?? false) {
                $premiosSnapshot = $apuesta->detalles->first()?->premios_snapshot;
                $premio = $manager->calcularPremioMultiSorteo(
                    $juego,
                    [
                        'amount_bs' => (float) $apuesta->amount_bs,
                        'amount_usd' => (float) $apuesta->amount_usd,
                    ],
                    $acierto,
                    $premiosSnapshot
                );

                $premioBs = (float) ($premio['premio_bs'] ?? 0);
                $premioUsd = (float) ($premio['premio_usd'] ?? 0);

                $apuesta->estado = 'ganadora';
                $apuesta->resultado_id = $resultado->id;
                $apuesta->resultado_ids = $acierto['meta']['resultado_ids'] ?? [];
                $apuesta->save();

                // Devengo del premio: se registra al marcar ganador, no al
                // cobrar. La participación lo usa aunque el ticket venza.
                DetalleApuesta::where('apuesta_id', $apuesta->id)->update([
                    'premio_ganado' => $premioBs > 0 ? $premioBs : null,
                    'premio_ganado_usd' => $premioUsd > 0 ? $premioUsd : null,
                ]);

                $ganadoras++;
                $ticketId = $apuesta->ticket_id;

                if ($ticketId) {
                    $ticketPremios[$ticketId] ??= ['bs' => 0, 'usd' => 0];
                    $ticketPremios[$ticketId]['bs'] += $premioBs;
                    $ticketPremios[$ticketId]['usd'] += $premioUsd;
                    $ticketsGanadores[$ticketId] = true;
                }

                continue;
            }

            if ($esUltima) {
                $apuesta->estado = 'perdida';
                $apuesta->resultado_id = $resultado->id;
                $apuesta->resultado_ids = null;
                $apuesta->save();

                DetalleApuesta::where('apuesta_id', $apuesta->id)->update([
                    'premio_ganado' => null,
                    'premio_ganado_usd' => null,
                ]);
            }
        }

        foreach ($ticketPremios as $ticketId => $premios) {
            Ticket::where('id', $ticketId)
                ->whereNull('premio_total_bs')
                ->update(['premio_total_bs' => 0, 'premio_total_usd' => 0]);

            Ticket::where('id', $ticketId)->increment('premio_total_bs', $premios['bs']);
            Ticket::where('id', $ticketId)->increment('premio_total_usd', $premios['usd']);
        }

        if (! empty($ticketsGanadores)) {
            Ticket::whereIn('id', array_keys($ticketsGanadores))
                ->where('estado', 'pendiente')
                ->update(['estado' => 'ganador']);
        }

        return $ganadoras;
    }

    /**
     * Verificar apuestas pendientes contra un resultado recién guardado
     */
    public function verificarGanadores(Resultado $resultado): int
    {
        $pluginManager = app(JuegoPluginManager::class);
        $plugin = $pluginManager->getPlugin($resultado->juego);

        if (! $plugin) {
            return 0;
        }

        $horaSorteo = $resultado->hora_sorteo;
        if ($horaSorteo && preg_match('/AM|PM/i', $horaSorteo)) {
            $horaSorteo = Carbon::createFromFormat('h:i A', trim($horaSorteo))->format('H:i:s');
        }

        $apuestas = Apuesta::with(['ticket', 'detalles'])
            ->where('juego_id', $resultado->juego_id)
            ->where('estado', 'pendiente')
            ->whereNull('resultado_id') // N5: no reprocesar lo ya liquidado
            ->whereDate('sorteo_hora', $resultado->fecha_sorteo->toDateString())
            ->whereTime('sorteo_hora', $horaSorteo)
            ->get()
            // La tripleta se liquida por día; no debe caer en el camino de un
            // solo resultado (se marcaría perdida en el primer sorteo).
            ->reject(fn (Apuesta $a) => $this->esMultiSorteo($a->combinacion ?? []));

        $ganadoras = 0;
        $ticketPremios = [];
        $ticketsGanadores = [];

        foreach ($apuestas as $apuesta) {
            $combinacion = $apuesta->combinacion;
            if (is_string($combinacion)) {
                $combinacion = json_decode($combinacion, true);
            }

            // REQ10/D5 (design §4): el dinero lo decide el MOTOR
            // (manager → PremiosEngine, acentos/comodines/config), nunca el
            // plugin legacy directo (que no normaliza ni lee config.premios).
            // S2/D4: con snapshot persistido al vender, se resuelve contra él
            // (override); null → config.premios actual (fallback legacy).
            $premiosSnapshot = $apuesta->detalles->first()?->premios_snapshot;

            $premio = $pluginManager->calcularPremio(
                $resultado->juego,
                [
                    'combinacion' => $combinacion ?? [],
                    'amount_bs' => (float) $apuesta->amount_bs,
                    'amount_usd' => (float) $apuesta->amount_usd,
                ],
                ['numeros_ganadores' => $resultado->numeros_ganadores],
                $premiosSnapshot
            );

            $premioBs = $premio['premio_bs'] ?? 0;
            $premioUsd = $premio['premio_usd'] ?? 0;

            if ($premioBs > 0 || $premioUsd > 0) {
                // D5 (REQ13): pendiente → ganadora (impaga), con resultado_id.
                $apuesta->estado = 'ganadora';
                $ganadoras++;

                $ticketId = $apuesta->ticket_id;
                if ($ticketId) {
                    if (! isset($ticketPremios[$ticketId])) {
                        $ticketPremios[$ticketId] = ['bs' => 0, 'usd' => 0];
                    }
                    $ticketPremios[$ticketId]['bs'] += $premioBs;
                    $ticketPremios[$ticketId]['usd'] += $premioUsd;
                    $ticketsGanadores[$ticketId] = true;
                }
            } else {
                // D5: pendiente → perdida.
                $apuesta->estado = 'perdida';
            }

            $apuesta->resultado_id = $resultado->id;
            $apuesta->save();

            // Devengo del premio: se registra al marcar ganador, no al
            // cobrar. La participación lo usa aunque el ticket venza.
            DetalleApuesta::where('apuesta_id', $apuesta->id)->update([
                'premio_ganado' => $premioBs > 0 ? $premioBs : null,
                'premio_ganado_usd' => $premioUsd > 0 ? $premioUsd : null,
            ]);
        }

        foreach ($ticketPremios as $ticketId => $premios) {
            // 3.5: premio_total_* se ACUMULA entre sorteos (increment), no se
            // sobreescribe. La columna es nullable: se normaliza a 0 antes del
            // primer increment (NULL + valor = NULL en MySQL).
            Ticket::where('id', $ticketId)
                ->whereNull('premio_total_bs')
                ->update(['premio_total_bs' => 0, 'premio_total_usd' => 0]);

            Ticket::where('id', $ticketId)
                ->increment('premio_total_bs', $premios['bs']);
            Ticket::where('id', $ticketId)
                ->increment('premio_total_usd', $premios['usd']);
        }

        if (! empty($ticketsGanadores)) {
            Ticket::whereIn('id', array_keys($ticketsGanadores))
                ->where('estado', 'pendiente')
                ->update(['estado' => 'ganador']);
        }

        return $ganadoras + $this->verificarMultiSorteo($resultado);
    }
}

/**
 * Señal interna reintentable: un movimiento de entidad cambió la banca de la
 * taquilla mientras la transacción de venta/anulación esperaba su lock de
 * mantenimiento. El wrapper `conBancaDeVentaBloqueada()` reintenta la
 * transacción completa con la cadena ya movida.
 */
final class BancaDeVentaCambiadaException extends \RuntimeException
{
    public function __construct(
        public readonly int $taquillaId,
        public readonly ?int $bancaEsperada,
        public readonly ?int $bancaActual,
    ) {
        parent::__construct('La banca de la taquilla cambió durante la operación. Reintente.');
    }
}
