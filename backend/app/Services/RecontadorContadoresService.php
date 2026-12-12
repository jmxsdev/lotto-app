<?php

namespace App\Services;

use App\Models\ContadorVenta;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Lotto\Kernel\Participaciones\Domain\EntidadRef;

/**
 * Recuento de los contadores de ventas desde las apuestas no anuladas.
 *
 * Semántica R4 (S9/S11): el contador de cada nivel es el agregado de su
 * subárbol en el árbol ACTUAL. El recuento REEMPLAZA los valores (upsert) en
 * lugar de ajustarlos incrementalmente, por lo que es idempotente y los
 * ancestros compartidos entre la cadena vieja y la nueva no se doble-cuentan.
 *
 * Este servicio NO abre transacciones: lo invoca el movimiento de entidades
 * (una única transacción move + validación + recuento) y el comando de
 * reparación completa, ambos con los locks de mantenimiento tomados.
 */
final class RecontadorContadoresService
{
    public function __construct(
        private readonly ParticipacionService $jerarquia,
    ) {}

    /**
     * Bloquea/lee en el MISMO orden que el move y la anulación:
     * banca (ya tomada por el caller) → apuestas → contadores.
     *
     * @param  EntidadRef[]  $refs
     */
    public function recontar(array $refs): void
    {
        $refs = $this->unicos($refs);

        $totales = $this->totales($refs, true);
        $this->bloquearContadores($refs);
        $this->persistir($refs, $totales);
    }

    /**
     * Reconstruye TODOS los contadores desde las apuestas no anuladas.
     */
    public function recontarTodo(): void
    {
        $this->persistirTodo($this->totalesGlobales());
    }

    /**
     * Bloquea las filas de contador de las entidades afectadas en orden
     * determinista (tipo, id). El rango por entidad también cubre los huecos,
     * de modo que una venta concurrente no puede insertar una fila nueva
     * antes del commit del recuento.
     *
     * Debe invocarse DESPUÉS de `totales(..., true)` (lectura bloqueante de
     * apuestas): el move y la anulación comparten el orden banca → apuestas
     * → contadores para no deadlockear.
     *
     * @param  EntidadRef[]  $refs
     */
    public function bloquearContadores(array $refs): void
    {
        foreach ($this->ordenados($refs) as $ref) {
            ContadorVenta::query()
                ->where('entidad_tipo', $ref->tipo)
                ->where('entidad_id', $ref->id)
                ->orderBy('juego_id')
                ->orderBy('moneda')
                ->lockForUpdate()
                ->get();
        }
    }

    /**
     * Totales por entidad/juego/moneda, en centavos.
     *
     * @param  EntidadRef[]  $refs
     * @return array<string, int>
     */
    public function totales(array $refs, bool $bloqueante = false): array
    {
        $refs = $this->unicos($refs);
        $taquillasPorRef = [];
        $todas = [];

        foreach ($refs as $ref) {
            $ids = $this->taquillasDe($ref);
            $taquillasPorRef[$ref->clave()] = $ids;

            foreach ($ids as $id) {
                $todas[$id] = true;
            }
        }

        if ($todas === []) {
            return [];
        }

        $agregados = $this->agregadosDe(array_keys($todas), $bloqueante);
        $totales = [];

        foreach ($refs as $ref) {
            foreach ($taquillasPorRef[$ref->clave()] as $taquillaId) {
                foreach ($agregados[$taquillaId] ?? [] as $fila) {
                    $clave = $this->clave($ref, $fila['juego_id'], $fila['moneda']);
                    $totales[$clave] = ($totales[$clave] ?? 0) + $fila['centavos'];
                }
            }
        }

        return $totales;
    }

    /**
     * Persiste los totales del scope y pone en cero las filas existentes de
     * ese scope que ya no tienen ventas (replace semantics).
     *
     * @param  EntidadRef[]  $refs
     * @param  array<string, int>  $totales
     */
    public function persistir(array $refs, array $totales): void
    {
        $filas = $totales;

        foreach ($this->existentes($refs) as $existente) {
            $clave = $this->claveDeFila($existente);

            if (! array_key_exists($clave, $filas)) {
                $filas[$clave] = 0;
            }
        }

        $this->upsert($filas);
    }

    /**
     * @return array<string, int>
     */
    private function totalesGlobales(): array
    {
        $totales = [];

        foreach ($this->agregadosGlobales() as $taquillaId => $filasEntidad) {
            foreach ($this->cadenaDeTaquilla((int) $taquillaId) as $ref) {
                foreach ($filasEntidad as $fila) {
                    $clave = $this->clave($ref, $fila['juego_id'], $fila['moneda']);
                    $totales[$clave] = ($totales[$clave] ?? 0) + $fila['centavos'];
                }
            }
        }

        return $totales;
    }

    /**
     * @param  array<string, int>  $totales
     */
    private function persistirTodo(array $totales): void
    {
        $filas = $totales;

        foreach (ContadorVenta::query()->get() as $existente) {
            $clave = $this->claveDeFila($existente);

            if (! array_key_exists($clave, $filas)) {
                $filas[$clave] = 0;
            }
        }

        $this->upsert($filas);
    }

    /**
     * @param  array<int, int>  $taquillaIds
     * @return array<int, array<int, array{juego_id: int, moneda: string, centavos: int}>>
     */
    private function agregadosDe(array $taquillaIds, bool $bloqueante): array
    {
        if ($taquillaIds === []) {
            return [];
        }

        if ($bloqueante) {
            return $this->agrupar($this->filasBloqueantes($taquillaIds));
        }

        $filas = DB::table('apuestas')
            ->whereIn('taquilla_id', $taquillaIds)
            ->whereNull('deleted_at')
            ->where('estado', '!=', 'anulada')
            ->groupBy('taquilla_id', 'juego_id')
            ->selectRaw('taquilla_id, juego_id, SUM(amount_bs) as bs, SUM(amount_usd) as usd')
            ->get();

        $agregados = [];

        foreach ($filas as $fila) {
            $taquillaId = (int) $fila->taquilla_id;
            $agregados[$taquillaId] = array_merge(
                $agregados[$taquillaId] ?? [],
                $this->monedasDe((int) $fila->juego_id, (float) $fila->bs, (float) $fila->usd),
            );
        }

        return $agregados;
    }

    /**
     * @return array<int, array<int, array{juego_id: int, moneda: string, centavos: int}>>
     */
    private function agregadosGlobales(): array
    {
        $filas = DB::table('apuestas')
            ->whereNull('deleted_at')
            ->where('estado', '!=', 'anulada')
            ->groupBy('taquilla_id', 'juego_id')
            ->selectRaw('taquilla_id, juego_id, SUM(amount_bs) as bs, SUM(amount_usd) as usd')
            ->get();

        $agregados = [];

        foreach ($filas as $fila) {
            $taquillaId = (int) $fila->taquilla_id;
            $agregados[$taquillaId] = array_merge(
                $agregados[$taquillaId] ?? [],
                $this->monedasDe((int) $fila->juego_id, (float) $fila->bs, (float) $fila->usd),
            );
        }

        return $agregados;
    }

    /**
     * Lectura BLOQUEANTE de las apuestas del scope.
     *
     * Necesaria en el move: garantiza leer el último estado comprometido
     * (REPEATABLE READ no refresca el snapshot) y serializa anulaciones
     * concurrentes que afecten el subárbol recalculado.
     *
     * @param  array<int, int>  $taquillaIds
     * @return Collection<int, object>
     */
    private function filasBloqueantes(array $taquillaIds): Collection
    {
        return DB::table('apuestas')
            ->whereIn('taquilla_id', $taquillaIds)
            ->whereNull('deleted_at')
            ->where('estado', '!=', 'anulada')
            ->orderBy('id')
            ->lockForUpdate()
            ->get(['id', 'taquilla_id', 'juego_id', 'amount_bs', 'amount_usd']);
    }

    /**
     * @param  Collection<int, object>  $filas
     * @return array<int, array<int, array{juego_id: int, moneda: string, centavos: int}>>
     */
    private function agrupar(Collection $filas): array
    {
        $porTaquilla = [];

        foreach ($filas as $fila) {
            $taquillaId = (int) $fila->taquilla_id;
            $juegoId = (int) $fila->juego_id;
            $bs = (int) round(((float) $fila->amount_bs) * 100);
            $usd = (int) round(((float) $fila->amount_usd) * 100);

            if ($bs > 0) {
                $porTaquilla[$taquillaId][$juegoId]['bs'] = ($porTaquilla[$taquillaId][$juegoId]['bs'] ?? 0) + $bs;
            }

            if ($usd > 0) {
                $porTaquilla[$taquillaId][$juegoId]['usd'] = ($porTaquilla[$taquillaId][$juegoId]['usd'] ?? 0) + $usd;
            }
        }

        $agregados = [];

        foreach ($porTaquilla as $taquillaId => $juegos) {
            foreach ($juegos as $juegoId => $monedas) {
                foreach ($monedas as $moneda => $centavos) {
                    $agregados[$taquillaId][] = [
                        'juego_id' => (int) $juegoId,
                        'moneda' => $moneda,
                        'centavos' => $centavos,
                    ];
                }
            }
        }

        return $agregados;
    }

    /**
     * @return array<int, array{juego_id: int, moneda: string, centavos: int}>
     */
    private function monedasDe(int $juegoId, float $bs, float $usd): array
    {
        $filas = [];

        $bsCentavos = (int) round($bs * 100);

        if ($bsCentavos > 0) {
            $filas[] = ['juego_id' => $juegoId, 'moneda' => 'bs', 'centavos' => $bsCentavos];
        }

        $usdCentavos = (int) round($usd * 100);

        if ($usdCentavos > 0) {
            $filas[] = ['juego_id' => $juegoId, 'moneda' => 'usd', 'centavos' => $usdCentavos];
        }

        return $filas;
    }

    /**
     * @return array<int, int>
     */
    private function taquillasDe(EntidadRef $ref): array
    {
        if ($ref->tipo === 'taquilla') {
            return [$ref->id];
        }

        $ids = [];

        foreach ($this->jerarquia->descendientes($ref) as $descendiente) {
            if ($descendiente->tipo === 'taquilla') {
                $ids[] = $descendiente->id;
            }
        }

        return $ids;
    }

    /**
     * @return EntidadRef[]
     */
    private function cadenaDeTaquilla(int $taquillaId): array
    {
        $ref = new EntidadRef('taquilla', $taquillaId);

        if ($this->jerarquia->entidad($ref) === null) {
            return [];
        }

        return array_merge([$ref], $this->jerarquia->ancestros($ref));
    }

    /**
     * @param  EntidadRef[]  $refs
     * @return Collection<int, ContadorVenta>
     */
    private function existentes(array $refs): Collection
    {
        $refs = $this->unicos($refs);

        if ($refs === []) {
            return collect();
        }

        return ContadorVenta::query()
            ->where(function ($query) use ($refs): void {
                foreach ($refs as $ref) {
                    $query->orWhere(function ($sub) use ($ref): void {
                        $sub->where('entidad_tipo', $ref->tipo)->where('entidad_id', $ref->id);
                    });
                }
            })
            ->get();
    }

    /**
     * @param  array<string, int>  $filas
     */
    private function upsert(array $filas): void
    {
        if ($filas === []) {
            return;
        }

        $lote = [];

        foreach ($filas as $clave => $centavos) {
            [$tipo, $id, $juegoId, $moneda] = explode('|', (string) $clave);

            $lote[] = [
                'entidad_tipo' => $tipo,
                'entidad_id' => (int) $id,
                'juego_id' => (int) $juegoId,
                'moneda' => $moneda,
                'acumulado_centavos' => (int) $centavos,
            ];
        }

        foreach (array_chunk($lote, 500) as $chunk) {
            ContadorVenta::upsert(
                $chunk,
                ['entidad_tipo', 'entidad_id', 'juego_id', 'moneda'],
                ['acumulado_centavos'],
            );
        }
    }

    private function clave(EntidadRef $ref, int $juegoId, string $moneda): string
    {
        return $ref->tipo.'|'.$ref->id.'|'.$juegoId.'|'.$moneda;
    }

    private function claveDeFila(ContadorVenta $fila): string
    {
        return $fila->entidad_tipo.'|'.$fila->entidad_id.'|'.$fila->juego_id.'|'.$fila->moneda;
    }

    /**
     * @param  EntidadRef[]  $refs
     * @return EntidadRef[]
     */
    private function unicos(array $refs): array
    {
        $unicos = [];

        foreach ($refs as $ref) {
            $unicos[$ref->clave()] = $ref;
        }

        return array_values($unicos);
    }

    /**
     * @param  EntidadRef[]  $refs
     * @return EntidadRef[]
     */
    private function ordenados(array $refs): array
    {
        $refs = $this->unicos($refs);

        usort($refs, fn (EntidadRef $a, EntidadRef $b): int => [$a->tipo, $a->id] <=> [$b->tipo, $b->id]);

        return $refs;
    }
}
