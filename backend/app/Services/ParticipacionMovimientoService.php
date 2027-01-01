<?php

namespace App\Services;

use App\Audit\AuditAction;
use App\Audit\AuditEventData;
use App\Audit\AuditReason;
use App\Audit\AuditRecorder;
use App\Audit\AuditScopeResolver;
use App\Models\Participacion;
use DateTimeImmutable;
use Illuminate\Database\Eloquent\Model;
use Lotto\Kernel\Jerarquia\Domain\EntidadRef;

/**
 * Movimiento de entidad (diseño participaciones §B/§C).
 *
 * Al mover una entidad a otro padre se revalida su participación vigente
 * contra el disponible del nuevo padre: si no cabe, 422 con
 * `maximo_permitido_bps` y el detalle en `hijos_afectados` (nunca cascada
 * automática). Si cabe, las filas vigentes se re-parentan y se auditan con
 * porcentaje antes/después + motivo. Una entidad inactiva no se mueve hasta
 * reactivarla.
 *
 * Los porcentajes son relativos al padre: el disponible del nuevo padre es el
 * 100% menos la suma de las participaciones vigentes de sus otros hijos.
 *
 * Debe invocarse dentro de la transacción del movimiento para que un
 * rechazo revierta también el resto de la actualización.
 */
final class ParticipacionMovimientoService
{
    public function __construct(
        private readonly ParticipacionService $participaciones,
        private readonly AuditRecorder $recorder,
        private readonly AuditScopeResolver $scopeResolver,
    ) {}

    public function mover(
        EntidadRef $hijo,
        EntidadRef $nuevoPadre,
        Model $modeloHijo,
        ?AuditReason $reason,
        ?string $reasonText,
        int $actorId,
    ): void {
        if (! (bool) $modeloHijo->getAttribute('active')) {
            abort(422, 'La entidad está inactiva; reactívala antes de moverla.');
        }

        $ahora = new DateTimeImmutable('now');

        $filas = Participacion::query()
            ->where('hijo_tipo', $hijo->tipo)
            ->where('hijo_id', $hijo->id)
            ->where('vigente_desde', '<=', $ahora)
            ->where(function ($query) use ($ahora): void {
                $query->whereNull('vigente_hasta')
                    ->orWhere('vigente_hasta', '>', $ahora);
            })
            ->orderByRaw('juego_id IS NULL DESC')
            ->orderBy('id')
            ->get();

        if ($filas->isEmpty()) {
            return;
        }

        $ajustes = [];
        $maximoPermitido = null;

        foreach ($filas as $fila) {
            $juegoId = $fila->juego_id !== null ? (int) $fila->juego_id : null;

            $disponibleBps = $this->participaciones
                ->estado($nuevoPadre, $juegoId, $ahora)['disponible']
                ->bps;

            if ($maximoPermitido === null || $juegoId === null) {
                $maximoPermitido = $disponibleBps;
            }

            if ((int) $fila->porcentaje_bps > $disponibleBps) {
                $ajustes[] = [
                    'entidad' => ['tipo' => $hijo->tipo, 'id' => $hijo->id],
                    'juego_id' => $juegoId,
                    'porcentaje_bps_actual' => (int) $fila->porcentaje_bps,
                    'maximo_permitido_bps' => $disponibleBps,
                ];
            }
        }

        if ($ajustes !== []) {
            throw new ParticipacionAsignacionInvalida(
                'La participación actual no cabe en el disponible del nuevo padre.',
                $maximoPermitido ?? 0,
                $ajustes,
            );
        }

        foreach ($filas as $fila) {
            $padreAnterior = ['tipo' => $fila->padre_tipo, 'id' => (int) $fila->padre_id];
            $porcentajeBps = (int) $fila->porcentaje_bps;
            $juegoId = $fila->juego_id !== null ? (int) $fila->juego_id : null;

            $fila->update([
                'padre_tipo' => $nuevoPadre->tipo,
                'padre_id' => $nuevoPadre->id,
                'updated_by' => $actorId,
            ]);

            $evento = (new AuditEventData(
                action: AuditAction::ParticipacionUpdated,
                entityType: $hijo->tipo,
                entityId: $hijo->id,
                scope: $this->scopeResolver->forModel($modeloHijo),
                before: [
                    'padre' => $padreAnterior,
                    'hijo' => ['tipo' => $hijo->tipo, 'id' => $hijo->id],
                    'juego_id' => $juegoId,
                    'porcentaje_bps' => $porcentajeBps,
                ],
                after: [
                    'padre' => ['tipo' => $nuevoPadre->tipo, 'id' => $nuevoPadre->id],
                    'hijo' => ['tipo' => $hijo->tipo, 'id' => $hijo->id],
                    'juego_id' => $juegoId,
                    'porcentaje_bps' => $porcentajeBps,
                ],
            ))->withReason($reason, $reasonText);

            $this->recorder->critical(AuditAction::ParticipacionUpdated, $evento);
        }
    }
}
