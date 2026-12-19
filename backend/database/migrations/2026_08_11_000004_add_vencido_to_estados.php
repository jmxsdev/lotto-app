<?php

use App\Support\Database\ValoresAdmitidos;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /**
     * Agrega el estado 'vencido' a los estados admitidos de apuestas y tickets.
     */
    public function up(): void
    {
        ValoresAdmitidos::reemplazar(
            'apuestas',
            'estado',
            ['pendiente', 'pagada', 'anulada', 'perdida', 'vencido'],
            'pendiente',
        );

        ValoresAdmitidos::reemplazar(
            'tickets',
            'estado',
            ['pendiente', 'pagada', 'anulada', 'ganador', 'vencido'],
            'pendiente',
        );
    }

    public function down(): void
    {
        ValoresAdmitidos::reemplazar(
            'apuestas',
            'estado',
            ['pendiente', 'pagada', 'anulada', 'perdida'],
            'pendiente',
        );

        ValoresAdmitidos::reemplazar(
            'tickets',
            'estado',
            ['pendiente', 'pagada', 'anulada', 'ganador'],
            'pendiente',
        );
    }
};
