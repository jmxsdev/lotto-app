<?php

namespace App\Console\Commands;

use App\Services\RecontadorContadoresService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Reparación completa de contadores de ventas (R4, S9).
 *
 * Reconstruye `contadores_ventas` desde las apuestas no anuladas y el árbol
 * actual. Es idempotente y seguro de correr repetidamente.
 */
class RecontarContadores extends Command
{
    protected $signature = 'contadores:recontar';

    protected $description = 'Reconstruye los contadores de ventas desde las apuestas no anuladas.';

    public function handle(RecontadorContadoresService $recontador): int
    {
        DB::transaction(function () use ($recontador): void {
            // Maintenance lock global: bloquea ventas, anulaciones y moves
            // mientras se reconstruyen todos los contadores.
            DB::table('bancas')->orderBy('id')->lockForUpdate()->get();

            $recontador->recontarTodo();
        });

        $this->info('Contadores de ventas reconstruidos desde apuestas no anuladas.');

        return self::SUCCESS;
    }
}
