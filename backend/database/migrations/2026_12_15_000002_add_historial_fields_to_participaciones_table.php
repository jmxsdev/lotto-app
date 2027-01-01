<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Historial de participación: porcentaje anterior y motivo de cada asignación.
 *
 * El actor vive en `created_by`; la API lo expone como nombre en `historial`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('participaciones', function (Blueprint $table): void {
            $table->unsignedSmallInteger('porcentaje_anterior_bps')->nullable()->after('porcentaje_bps');
            $table->string('reason_code', 64)->nullable()->after('porcentaje_anterior_bps');
            $table->string('reason_text', 500)->nullable()->after('reason_code');
        });
    }

    public function down(): void
    {
        Schema::table('participaciones', function (Blueprint $table): void {
            $table->dropColumn(['porcentaje_anterior_bps', 'reason_code', 'reason_text']);
        });
    }
};
