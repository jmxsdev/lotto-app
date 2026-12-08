<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('contadores_ventas', function (Blueprint $table) {
            $table->id();
            $table->string('entidad_tipo', 32);
            $table->unsignedBigInteger('entidad_id');
            $table->unsignedBigInteger('juego_id');
            $table->string('moneda', 3);
            $table->unsignedBigInteger('acumulado_centavos')->default(0);
            $table->timestamps();

            $table->unique(
                ['entidad_tipo', 'entidad_id', 'juego_id', 'moneda'],
                'contador_ventas_unique',
            );
            $table->index(
                ['entidad_tipo', 'entidad_id', 'juego_id'],
                'contador_ventas_scope_index',
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('contadores_ventas');
    }
};
