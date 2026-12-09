<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * D-12 — clave operativa por entidad, no heredable. El padre define la
 * clave de su hijo; la validación usa solo la fila propia.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('claves_operativas', function (Blueprint $table): void {
            $table->id();
            $table->string('entidad_tipo', 32);
            $table->unsignedBigInteger('entidad_id');
            $table->string('tipo', 32);
            $table->string('hash');
            $table->boolean('activa')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['entidad_tipo', 'entidad_id', 'tipo'], 'clave_operativa_unique');
        });

        Schema::create('intentos_clave_operativa', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('entidad_tipo', 32);
            $table->unsignedBigInteger('entidad_id');
            $table->string('tipo', 32);
            $table->unsignedSmallInteger('intentos_fallidos')->default(0);
            $table->dateTime('bloqueada_hasta')->nullable();
            $table->timestamps();

            $table->unique(
                ['user_id', 'entidad_tipo', 'entidad_id', 'tipo'],
                'intento_clave_unique',
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('intentos_clave_operativa');
        Schema::dropIfExists('claves_operativas');
    }
};
