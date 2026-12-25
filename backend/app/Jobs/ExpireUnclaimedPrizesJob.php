<?php

namespace App\Jobs;

use App\Audit\AuditAction;
use App\Audit\AuditContext;
use App\Audit\AuditEventData;
use App\Audit\AuditRecorder;
use App\Audit\AuditScopeResolver;
use App\Models\Apuesta;
use App\Models\Taquilla;
use App\Models\Ticket;
use App\Services\ConfiguracionEntidadService;
use Carbon\Carbon;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Lotto\Kernel\Configuracion\Domain\ParametroConfiguracion;

class ExpireUnclaimedPrizesJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Execute the job.
     *
     * Encuentra tickets con estado='ganador' cuya vigencia efectiva de premios
     * ha expirado y los marca como 'vencido'.
     *
     * La vigencia efectiva sale de `configuraciones_entidad` a lo largo de la
     * cadena del árbol. NULL = nunca expira: esos tickets se ignoran.
     *
     * Idempotente: WHERE tickets.estado='ganador' garantiza que tickets ya vencidos
     * no se reprocesan.
     */
    public function handle(): void
    {
        Log::info('=== INICIO ExpireUnclaimedPrizesJob ===');

        $context = app(AuditContext::class);
        $context->reset();
        $context->forSystem(
            'job:ExpireUnclaimedPrizesJob',
            $this->jobId(),
            $this->queueName(),
            'job',
        );

        try {
            $this->execute();
        } finally {
            $context->reset();
        }

        Log::info('=== FIN ExpireUnclaimedPrizesJob ===');
    }

    private function execute(): void
    {
        $candidatos = DB::table('tickets')
            ->where('estado', 'ganador')
            ->select('id', 'created_at', 'taquilla_id')
            ->get();

        $configuracion = app(ConfiguracionEntidadService::class);
        $vigencias = [];
        $expirados = 0;

        foreach ($candidatos as $candidato) {
            $taquillaId = (int) $candidato->taquilla_id;

            if (! array_key_exists($taquillaId, $vigencias)) {
                $taquilla = Taquilla::find($taquillaId);
                $vigencias[$taquillaId] = $taquilla === null
                    ? null
                    : $configuracion->valorEfectivo(
                        $taquilla,
                        ParametroConfiguracion::VigenciaPremios,
                    );
            }

            $vigencia = $vigencias[$taquillaId];

            if ($vigencia === null) {
                continue;
            }

            $fechaLimite = now()->subDays((int) $vigencia);
            $createdAt = Carbon::parse($candidato->created_at);

            // Solo expira si la fecha de creación es anterior al límite
            if (! $createdAt->lt($fechaLimite)) {
                continue;
            }

            // P0 fail-closed: una transacción por ticket. Si la auditoría
            // falla, ticket y apuestas quedan intactos para el próximo ciclo.
            $expirados += DB::transaction(function () use ($candidato): int {
                // Doble verificación: solo si aún está en estado 'ganador'
                $ticket = Ticket::where('id', $candidato->id)
                    ->where('estado', 'ganador')
                    ->lockForUpdate()
                    ->first();

                if (! $ticket) {
                    return 0;
                }

                $apuestaIds = Apuesta::where('ticket_id', $ticket->id)
                    ->pluck('id')
                    ->map(static fn (mixed $id): int => (int) $id)
                    ->all();

                // Auditoría/registro del premio que expira: el monto se
                // conserva en detalle_apuestas y se deja en la evidencia.
                // No se muestra en la consulta de participación.
                $premios = DB::table('detalle_apuestas')
                    ->whereIn('apuesta_id', $apuestaIds)
                    ->selectRaw('COALESCE(SUM(premio_ganado), 0) as bs, COALESCE(SUM(premio_ganado_usd), 0) as usd')
                    ->first();

                $ticket->update(['estado' => 'vencido']);

                // Marcar también todas las apuestas del ticket como vencidas
                Apuesta::where('ticket_id', $ticket->id)
                    ->update(['estado' => 'vencido']);

                // WU-8a: el ticket es la unidad auditada aquí; `bet.expired`
                // pertenece a MarcarApuestasVencidasJob, donde la apuesta es
                // la unidad de transición.
                app(AuditRecorder::class)->critical(
                    AuditAction::TicketExpired,
                    new AuditEventData(
                        action: AuditAction::TicketExpired,
                        entityType: 'ticket',
                        entityId: (int) $ticket->id,
                        scope: app(AuditScopeResolver::class)->forModel($ticket),
                        before: ['estado' => 'ganador'],
                        after: ['estado' => 'vencido'],
                        context: [
                            'apuestas' => $apuestaIds,
                            'apuestas_count' => count($apuestaIds),
                            'premios_bs' => round((float) ($premios->bs ?? 0), 2),
                            'premios_usd' => round((float) ($premios->usd ?? 0), 2),
                        ],
                    ),
                );

                return 1;
            });
        }

        Log::info("ExpireUnclaimedPrizesJob: {$expirados} tickets marcados como vencido.");
    }

    private function jobId(): ?string
    {
        $id = $this->job?->getJobId();

        if ($id === null) {
            return null;
        }

        $id = (string) $id;

        return $id !== '' ? $id : null;
    }

    private function queueName(): ?string
    {
        $queue = $this->job?->getQueue() ?? $this->queue;

        return is_string($queue) && $queue !== '' ? $queue : null;
    }
}
