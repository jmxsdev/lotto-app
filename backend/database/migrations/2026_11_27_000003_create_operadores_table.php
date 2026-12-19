<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('operadores', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained('users')->cascadeOnDelete();
            $table->enum('entidad_tipo', [
                'super_master',
                'master',
                'banca',
                'grupo',
                'agencia',
                'taquilla',
            ]);
            $table->unsignedBigInteger('entidad_id');
            $table->boolean('active')->default(true);
        });

        if (DB::connection()->getDriverName() === 'pgsql') {
            // Un solo operador activo por entidad: el índice parcial solo cubre
            // las filas activas, así que los inactivos conviven sin chocar.
            DB::statement(
                'CREATE UNIQUE INDEX operadores_un_solo_activo_por_entidad '
                .'ON operadores (entidad_tipo, entidad_id) WHERE active'
            );

            return;
        }

        // MySQL no tiene índices parciales: la unicidad se apoya en una columna
        // generada que vale `entidad_id` solo cuando la fila está activa.
        Schema::table('operadores', function (Blueprint $table): void {
            $table->unsignedBigInteger('entidad_activa_id')
                ->nullable()
                ->storedAs('IF(active, entidad_id, NULL)');
            $table->unique(['entidad_tipo', 'entidad_activa_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('operadores');
    }
};
