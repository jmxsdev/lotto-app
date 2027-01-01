<?php

namespace App\Services;

use App\Models\ContadorVenta as ContadorModelo;
use Illuminate\Support\Facades\DB;
use Lotto\Kernel\Compartido\Domain\Moneda;
use Lotto\Kernel\Limites\Domain\ContadorVentas as ContadorKernel;
use Lotto\Kernel\Limites\Domain\EvaluadorVenta;
use Lotto\Kernel\Limites\Domain\LimiteVentas;
use Lotto\Kernel\Limites\Domain\ResultadoVenta;

/**
 * Adaptador atómico del contador A (entidad + juego + moneda).
 *
 * El límite se recibe desde la capa de configuración; este servicio solo
 * evalúa y registra el acumulado de forma transaccional.
 */
final class ContadorVentasService
{
    public function __construct(
        private readonly EvaluadorVenta $evaluador,
    ) {}

    /**
     * Revierte una venta previamente acumulada (anulación). No falla si la
     * fila o el límite ya no existen; el acumulado nunca baja de cero.
     */
    public function revertir(
        string $entidadTipo,
        int $entidadId,
        int $juegoId,
        string $moneda,
        int $montoCentavos,
    ): void {
        if ($montoCentavos <= 0) {
            return;
        }

        DB::transaction(function () use ($entidadTipo, $entidadId, $juegoId, $moneda, $montoCentavos): void {
            $contador = ContadorModelo::query()
                ->where('entidad_tipo', $entidadTipo)
                ->where('entidad_id', $entidadId)
                ->where('juego_id', $juegoId)
                ->where('moneda', $moneda)
                ->lockForUpdate()
                ->first();

            if ($contador === null) {
                return;
            }

            $contador->update([
                'acumulado_centavos' => max(0, (int) $contador->acumulado_centavos - $montoCentavos),
            ]);
        });
    }

    /**
     * Evalúa la venta contra el máximo (null = sin límite: siempre permitida)
     * y registra el acumulado. La venta se acumula SIEMPRE (haya o no límite)
     * para que la anulación sea simétrica aunque el límite cambie después.
     */
    public function evaluarYRegistrar(
        string $entidadTipo,
        int $entidadId,
        int $juegoId,
        string $moneda,
        int $montoCentavos,
        ?int $maximoCentavos = null,
    ): ResultadoVenta {
        $monedaEnum = Moneda::tryFrom($moneda);

        if ($monedaEnum === null) {
            return ResultadoVenta::denegado('La moneda no es válida.');
        }

        return DB::transaction(function () use (
            $entidadTipo,
            $entidadId,
            $juegoId,
            $moneda,
            $montoCentavos,
            $maximoCentavos,
            $monedaEnum,
        ): ResultadoVenta {
            // Creación atómica sin bloquear una fila inexistente: el upsert
            // crea la fila o toma el lock de la existente (sin upgrade S→X, que
            // haría deadlock entre transacciones concurrentes). El
            // `lockForUpdate` siguiente serializa el acumulado sobre una fila
            // que ya existe.
            $ahora = now()->format('Y-m-d H:i:s');

            DB::statement(
                'INSERT INTO contadores_ventas'
                .' (entidad_tipo, entidad_id, juego_id, moneda, acumulado_centavos, created_at, updated_at)'
                .' VALUES (?, ?, ?, ?, 0, ?, ?)'
                .($this->esPostgres()
                    ? ' ON CONFLICT (entidad_tipo, entidad_id, juego_id, moneda) DO NOTHING'
                    : ' ON DUPLICATE KEY UPDATE acumulado_centavos = acumulado_centavos'),
                [$entidadTipo, $entidadId, $juegoId, $moneda, $ahora, $ahora],
            );

            $contador = ContadorModelo::query()
                ->where('entidad_tipo', $entidadTipo)
                ->where('entidad_id', $entidadId)
                ->where('juego_id', $juegoId)
                ->where('moneda', $moneda)
                ->lockForUpdate()
                ->firstOrFail();

            $kernel = new ContadorKernel(
                $monedaEnum,
                (int) $contador->acumulado_centavos,
            );

            if ($maximoCentavos === null) {
                if ($montoCentavos <= 0) {
                    return ResultadoVenta::denegado('El monto debe ser positivo.');
                }

                $contador->increment('acumulado_centavos', $montoCentavos);

                return ResultadoVenta::permitido(0);
            }

            $resultado = $this->evaluador->evaluar(
                new LimiteVentas($monedaEnum, $maximoCentavos),
                $kernel,
                $montoCentavos,
            );

            if ($resultado->esPermitido()) {
                $contador->increment('acumulado_centavos', $montoCentavos);
            }

            return $resultado;
        });
    }

    /**
     * El upsert atómico del contador se escribe con la sintaxis del motor: el
     * proyecto corre sobre PostgreSQL y el `ON DUPLICATE KEY UPDATE` de MySQL
     * no es SQL válido ahí.
     */
    private function esPostgres(): bool
    {
        return DB::connection()->getDriverName() === 'pgsql';
    }
}
