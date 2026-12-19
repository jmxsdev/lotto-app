<?php

use App\Support\Database\ValoresAdmitidos;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Agrega el tipo 'devolucion' a los tipos admitidos de pagos.
     */
    public function up(): void
    {
        ValoresAdmitidos::reemplazar(
            'pagos',
            'tipo',
            ['ingreso', 'egreso', 'devolucion'],
            null,
            false,
        );
    }

    public function down(): void
    {
        // Revertir solo si no existen pagos de tipo devolucion
        $devoluciones = DB::table('pagos')->where('tipo', 'devolucion')->count();
        if ($devoluciones > 0) {
            throw new RuntimeException(
                'No se puede revertir: existen pagos con tipo devolucion.'
            );
        }

        ValoresAdmitidos::reemplazar(
            'pagos',
            'tipo',
            ['ingreso', 'egreso'],
            null,
            false,
        );
    }
};
