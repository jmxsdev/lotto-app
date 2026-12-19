<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('configuraciones_entidad', function (Blueprint $table) {
            $table->id();
            $table->string('entidad_tipo', 32);
            $table->unsignedBigInteger('entidad_id');
            $table->string('clave', 64);
            $table->jsonb('valor')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(
                ['entidad_tipo', 'entidad_id', 'clave'],
                'configuracion_entidad_unique',
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('configuraciones_entidad');
    }
};
