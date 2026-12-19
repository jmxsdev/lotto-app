<?php

use App\Support\Database\ValoresAdmitidos;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        ValoresAdmitidos::reemplazar(
            'tickets',
            'estado',
            ['pendiente', 'pagada', 'anulada', 'ganador'],
            'pendiente',
        );
    }

    public function down(): void
    {
        ValoresAdmitidos::reemplazar(
            'tickets',
            'estado',
            ['pendiente', 'pagada', 'anulada'],
            'pendiente',
        );
    }
};
