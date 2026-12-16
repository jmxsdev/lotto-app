<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Crea la tabla genérica de límites por juego y entidad.
     *
     * Cada fila pertenece a una entidad de la jerarquía completa
     * (super_master | master | banca | grupo | agencia | taquilla) y a una
     * moneda. La unicidad es por juego + entidad + moneda; los índices
     * cubren la búsqueda por entidad y por juego/moneda.
     *
     * Idempotente: si la tabla ya existe (deploy interrumpido en un DDL no
     * transaccional, o BD pre-provisionada sin registro de migración), se
     * omite la creación para que `migrate --force` no falle con 42S01.
     */
    public function up(): void
    {
        if (Schema::hasTable('juego_limites')) {
            return;
        }

        Schema::create('juego_limites', function (Blueprint $table) {
            $table->id();
            $table->foreignId('juego_id')->constrained('juegos')->onDelete('cascade');
            $table->string('entidad_tipo', 32);
            $table->unsignedBigInteger('entidad_id');
            $table->string('moneda', 8);
            $table->decimal('limite_minimo', 12, 2)->nullable();
            $table->decimal('limite_maximo', 12, 2)->nullable();
            $table->integer('limite_tiempo')->nullable()->comment('minutes');
            $table->timestamps();

            $table->unique(
                ['juego_id', 'entidad_tipo', 'entidad_id', 'moneda'],
                'juego_limites_entidad_unique',
            );
            $table->index(
                ['entidad_tipo', 'entidad_id', 'juego_id', 'moneda'],
                'juego_limites_entidad_scope_index',
            );
            $table->index(['juego_id', 'moneda'], 'juego_limites_juego_moneda_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('juego_limites');
    }
};
