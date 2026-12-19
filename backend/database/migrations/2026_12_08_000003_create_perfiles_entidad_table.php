<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('perfiles_entidad', function (Blueprint $table) {
            $table->id();
            $table->string('entidad_tipo', 32);
            $table->unsignedBigInteger('entidad_id');
            $table->jsonb('contacto')->nullable();
            $table->jsonb('fiscal')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(
                ['entidad_tipo', 'entidad_id'],
                'perfil_entidad_unique',
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('perfiles_entidad');
    }
};
