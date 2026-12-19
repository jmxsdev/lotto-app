<?php

use App\Support\Database\ValoresAdmitidos;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Agrega el estado `ganadora` a los estados admitidos de `apuestas`.
 *
 * Transiciones: `pendiente → ganadora` (premio > 0, con `resultado_id`) →
 * `pagada` (pago manual). `vencido` YA existe en el conjunto (migración
 * `2026_08_11_000004_add_vencido_to_estados`); no se duplica.
 *
 * Reversible: las filas `ganadora` vuelven a `pendiente` (conservando su
 * `resultado_id` para no re-liquidar como nuevas) y se restaura el conjunto
 * previo.
 */
return new class extends Migration
{
    public function up(): void
    {
        ValoresAdmitidos::reemplazar(
            'apuestas',
            'estado',
            ['pendiente', 'pagada', 'anulada', 'perdida', 'vencido', 'ganadora'],
            'pendiente',
        );
    }

    public function down(): void
    {
        // Evita dejar filas fuera del conjunto: primero se reubica la fila.
        DB::statement("UPDATE apuestas SET estado = 'pendiente' WHERE estado = 'ganadora'");

        ValoresAdmitidos::reemplazar(
            'apuestas',
            'estado',
            ['pendiente', 'pagada', 'anulada', 'perdida', 'vencido'],
            'pendiente',
        );
    }
};
