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
     * Evaluar y acumular la venta en el contador de la entidad.
     *
     * El máximo es opcional: sin máximo no hay validación, pero el acumulado
     * SIEMPRE se incrementa (semántica R4: el contador no depende de que
     * exista un límite configurado).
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

        $limite = $maximoCentavos !== null
            ? new LimiteVentas($monedaEnum, $maximoCentavos)
            : null;

        return DB::transaction(function () use (
            $entidadTipo,
            $entidadId,
            $juegoId,
            $moneda,
            $montoCentavos,
            $limite,
            $monedaEnum,
        ): ResultadoVenta {
            $contador = ContadorModelo::query()
                ->where('entidad_tipo', $entidadTipo)
                ->where('entidad_id', $entidadId)
                ->where('juego_id', $juegoId)
                ->where('moneda', $moneda)
                ->lockForUpdate()
                ->first();

            if ($contador === null) {
                // Creación on demand segura ante carreras: createOrFirst
                // absorbe la violación de unique y luego se bloquea la fila.
                ContadorModelo::query()->firstOrCreate(
                    [
                        'entidad_tipo' => $entidadTipo,
                        'entidad_id' => $entidadId,
                        'juego_id' => $juegoId,
                        'moneda' => $moneda,
                    ],
                    ['acumulado_centavos' => 0],
                );

                $contador = ContadorModelo::query()
                    ->where('entidad_tipo', $entidadTipo)
                    ->where('entidad_id', $entidadId)
                    ->where('juego_id', $juegoId)
                    ->where('moneda', $moneda)
                    ->lockForUpdate()
                    ->first();
            }

            if ($contador === null) {
                return ResultadoVenta::denegado('No se pudo crear el contador de ventas.');
            }

            if ($limite === null) {
                $contador->increment('acumulado_centavos', $montoCentavos);

                return ResultadoVenta::permitido(0);
            }

            $kernel = new ContadorKernel(
                $monedaEnum,
                (int) $contador->acumulado_centavos,
            );

            $resultado = $this->evaluador->evaluar($limite, $kernel, $montoCentavos);

            if ($resultado->esPermitido()) {
                $contador->increment('acumulado_centavos', $montoCentavos);
            }

            return $resultado;
        });
    }
}
