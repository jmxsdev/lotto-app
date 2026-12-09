<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * F3b-10c — retiro del modelo de comisiones.
 *
 * - Elimina `comision_defaults` (default global por moneda).
 * - Elimina `juego_limites.porcentaje_pago` y la participación legacy.
 * - Conserva `cierres_caja.comision_bs_equivalent` como columna histórica:
 *   los cierres nuevos la escriben en 0 y la distribución vive en el módulo
 *   de participaciones (consulta, no asiento persistido).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('comision_defaults');

        if (! Schema::hasTable('juego_limites')) {
            return;
        }

        $columnas = array_values(array_filter(
            ['porcentaje_pago', 'participacion'],
            static fn (string $columna): bool => Schema::hasColumn('juego_limites', $columna),
        ));

        if ($columnas !== []) {
            Schema::table('juego_limites', function (Blueprint $table) use ($columnas): void {
                $table->dropColumn($columnas);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('juego_limites')) {
            Schema::table('juego_limites', function (Blueprint $table): void {
                if (! Schema::hasColumn('juego_limites', 'porcentaje_pago')) {
                    $table->decimal('porcentaje_pago', 5, 2)->nullable();
                }

                if (! Schema::hasColumn('juego_limites', 'participacion')) {
                    $table->decimal('participacion', 10, 2)->nullable();
                }
            });
        }

        if (! Schema::hasTable('comision_defaults')) {
            Schema::create('comision_defaults', function (Blueprint $table): void {
                $table->id();
                $table->enum('moneda', ['bs', 'usd'])->unique();
                $table->decimal('porcentaje_pago', 5, 2)->nullable();
                $table->timestamps();
            });
        }
    }
};
