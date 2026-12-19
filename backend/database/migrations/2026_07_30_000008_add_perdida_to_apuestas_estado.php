<?php

use App\Support\Database\ValoresAdmitidos;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        ValoresAdmitidos::reemplazar(
            'apuestas',
            'estado',
            ['pendiente', 'pagada', 'anulada', 'perdida'],
            'pendiente',
        );
    }

    public function down(): void
    {
        ValoresAdmitidos::reemplazar(
            'apuestas',
            'estado',
            ['pendiente', 'pagada', 'anulada'],
            'pendiente',
        );
    }
};
