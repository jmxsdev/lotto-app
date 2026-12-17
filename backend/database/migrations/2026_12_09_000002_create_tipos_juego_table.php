<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * F3b-05c — catálogo de tipos de juego definido por el sistema.
 *
 * `limites_schema` describe qué columnas ve el panel y qué valida el backend;
 * permite loterías y apuestas deportivas sin hardcodear tipos en el código.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tipos_juego', function (Blueprint $table): void {
            $table->id();
            $table->string('codigo', 64)->unique();
            $table->string('nombre', 120);
            $table->boolean('activo')->default(true);
            $table->json('limites_schema')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tipos_juego');
    }
};
