<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Retira la columna heredada `users.clave_cierre`.
 *
 * Las claves operativas viven en `claves_operativas` por entidad; el cierre
 * ya no consulta ni escribe columnas de usuario.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'clave_cierre')) {
            return;
        }

        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('clave_cierre');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->string('clave_cierre')->nullable();
        });
    }
};
