<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Registro del principal de sistema.
     *
     * La identidad vive en `users` (nombre, email y credencial); esta tabla
     * solo marca cuál de esos usuarios es el principal de sistema. El motivo
     * del alta no es columna: queda en la auditoría.
     */
    public function up(): void
    {
        Schema::create('system_admins', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained('users');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('system_admins');
    }
};
