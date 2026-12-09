<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * D-13 — participación por juego/global.
 *
 * No guarda un `parent_id` de configuración: el padre de la fila es el padre
 * actual del árbol en el momento de la asignación. La fila por juego
 * (`juego_id` no nulo) reemplaza a la global (`juego_id` nulo).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('participaciones', function (Blueprint $table): void {
            $table->id();
            $table->string('padre_tipo', 32);
            $table->unsignedBigInteger('padre_id');
            $table->string('hijo_tipo', 32);
            $table->unsignedBigInteger('hijo_id');
            $table->unsignedBigInteger('juego_id')->nullable();
            $table->unsignedSmallInteger('porcentaje_bps');
            $table->dateTime('vigente_desde');
            $table->dateTime('vigente_hasta')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(
                ['padre_tipo', 'padre_id', 'juego_id', 'vigente_hasta'],
                'participacion_padre_juego_vigencia_index',
            );
            $table->index(
                ['hijo_tipo', 'hijo_id', 'juego_id', 'vigente_hasta'],
                'participacion_hijo_juego_vigencia_index',
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('participaciones');
    }
};
