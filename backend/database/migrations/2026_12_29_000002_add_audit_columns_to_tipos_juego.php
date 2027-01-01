<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Columnas de auditoría (`created_by` / `updated_by`) para el catálogo de tipos
 * de juego. Se agregan en una migración nueva para no reescribir la migración
 * histórica que crea la tabla.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tipos_juego', function (Blueprint $table): void {
            if (! Schema::hasColumn('tipos_juego', 'created_by')) {
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            }

            if (! Schema::hasColumn('tipos_juego', 'updated_by')) {
                $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            }
        });
    }

    public function down(): void
    {
        Schema::table('tipos_juego', function (Blueprint $table): void {
            if (Schema::hasColumn('tipos_juego', 'created_by')) {
                $table->dropConstrainedForeignId('created_by');
            }

            if (Schema::hasColumn('tipos_juego', 'updated_by')) {
                $table->dropConstrainedForeignId('updated_by');
            }
        });
    }
};
