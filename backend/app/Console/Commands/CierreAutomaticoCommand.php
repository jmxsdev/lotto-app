<?php

namespace App\Console\Commands;

use App\Models\CierreCaja;
use App\Models\Taquilla;
use App\Services\ActivacionEfectivaService;
use App\Services\CierreService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Collection;
use Lotto\Kernel\Cierre\Domain\DiasPendientesDeCierre;
use Throwable;

/**
 * Cierre automático diario de caja.
 *
 * Cierra el día calendario ya terminado de cada taquilla elegible
 * (efectivamente activa, no eliminada y sin marca de desactivación por
 * ancestro) con una fila automática. Sin opciones procesa todos los días
 * pendientes; con `--day` procesa solo ese día, que debe ser un día ya
 * terminado.
 *
 * Es idempotente y recupera días perdidos: los procesa en orden ascendente y,
 * si un día falla, la cadena de esa taquilla se detiene ahí (los días
 * posteriores no se crean) y la próxima corrida reintenta desde el fallido.
 */
class CierreAutomaticoCommand extends Command
{
    protected $signature = 'cierre:automatico {--day= : Día calendario ya terminado a cerrar (YYYY-MM-DD)}';

    protected $description = 'Cierra el día calendario de cada taquilla activa con una fila automática';

    public function handle(CierreService $servicio, ActivacionEfectivaService $activacion): int
    {
        $diaSolicitado = null;
        $opcion = $this->option('day');

        if (is_string($opcion) && $opcion !== '') {
            $diaSolicitado = $this->resolverDia($opcion);

            if ($diaSolicitado === null) {
                $this->error("El día [{$opcion}] no es una fecha válida con formato YYYY-MM-DD.");

                return self::FAILURE;
            }

            if ($diaSolicitado->greaterThanOrEqualTo(now()->startOfDay())) {
                $this->error('Solo se pueden cerrar días ya terminados.');

                return self::FAILURE;
            }
        }

        $creados = 0;
        $omitidos = 0;
        $fallidos = 0;

        foreach ($this->taquillasElegibles($activacion) as $taquilla) {
            $dias = $this->diasPendientes($taquilla, $diaSolicitado);

            if ($dias === []) {
                // Sin días pendientes no hay nada que omitir: solo se informa
                // cuando se pidió un día concreto que la taquilla no tiene
                // pendiente.
                if ($diaSolicitado !== null) {
                    $omitidos++;
                    $this->line(sprintf(
                        'Taquilla %d, día %s: omitido (el día no está pendiente para esta taquilla).',
                        $taquilla->id,
                        $diaSolicitado->format('Y-m-d'),
                    ));
                }

                continue;
            }

            foreach ($dias as $dia) {
                try {
                    $resultado = $servicio->cerrarDiaAutomatico($taquilla, $dia);
                } catch (Throwable $e) {
                    $fallidos++;
                    $this->error(sprintf(
                        'Taquilla %d, día %s: %s',
                        $taquilla->id,
                        $dia->format('Y-m-d'),
                        $e->getMessage(),
                    ));

                    // La cadena de la taquilla se detiene en el día fallido.
                    break;
                }

                if ($resultado['estado'] === 'creado') {
                    $creados++;

                    continue;
                }

                $omitidos++;
                $this->line(sprintf(
                    'Taquilla %d, día %s: omitido (%s)',
                    $taquilla->id,
                    $dia->format('Y-m-d'),
                    (string) $resultado['motivo'],
                ));
            }
        }

        $this->line("creados: {$creados}");
        $this->line("omitidos: {$omitidos}");
        $this->line("fallidos: {$fallidos}");

        return $fallidos > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Taquillas elegibles: efectivamente activas.
     *
     * La activación efectiva se resuelve con `ActivacionEfectivaService`: el
     * flag propio de la taquilla y la cadena de flags propios de sus ancestros
     * (agencia → grupo → banca). La marca de desactivación por ancestro NO se
     * refleja en `active` (la escribe `MarcaDesactivacionAncestroService` sin
     * tocar el flag propio), así que el predicado sigue exigiendo que no esté
     * vigente. Las taquillas eliminadas quedan fuera por SoftDeletes.
     *
     * @return Collection<int, Taquilla>
     */
    private function taquillasElegibles(ActivacionEfectivaService $activacion)
    {
        return Taquilla::query()
            ->with(['grupo.banca', 'agencia'])
            ->where('active', true)
            ->whereNull('desactivado_por_tipo')
            ->whereNull('desactivado_por_id')
            ->orderBy('id')
            ->get()
            ->filter(fn (Taquilla $taquilla): bool => $activacion->estadoTaquilla($taquilla)['active'])
            ->values();
    }

    /**
     * Días pendientes de la taquilla, en orden ascendente.
     *
     * Con `--day` devuelve solo ese día si está pendiente; si no lo está
     * (ya tiene fila automática, es anterior a la creación de la taquilla o
     * no corresponde a la ventana de recuperación) devuelve vacío.
     *
     * @return array<int, \DateTimeImmutable>
     */
    private function diasPendientes(Taquilla $taquilla, ?Carbon $diaSolicitado): array
    {
        $ultimoAutomatico = CierreCaja::where('taquilla_id', $taquilla->id)
            ->whereNotNull('dia_cierre')
            ->orderByDesc('dia_cierre')
            ->first();

        $pendientes = DiasPendientesDeCierre::enumerar(
            $ultimoAutomatico?->dia_cierre,
            $taquilla->created_at,
            now(),
        );

        if ($diaSolicitado === null) {
            return $pendientes;
        }

        foreach ($pendientes as $dia) {
            if ($dia->format('Y-m-d') === $diaSolicitado->format('Y-m-d')) {
                return [$dia];
            }
        }

        return [];
    }

    private function resolverDia(string $valor): ?Carbon
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $valor) !== 1) {
            return null;
        }

        try {
            $dia = Carbon::createFromFormat('Y-m-d', $valor)->startOfDay();
        } catch (Throwable) {
            return null;
        }

        return $dia->format('Y-m-d') === $valor ? $dia : null;
    }
}
