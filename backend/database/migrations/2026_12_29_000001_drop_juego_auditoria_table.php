<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Retira la tabla legacy `juego_auditoria`.
 *
 * La evidencia histórica ya vive en `audit_events` (migración
 * `2026_11_05_000003_migrate_juego_auditoria_to_audit_events`) y ningún
 * código escribe ni lee esta tabla: el modelo `JuegoAuditoria` y la
 * relación `Juego::auditoria()` se retiraron junto con los comandos
 * `pagos:auditar-legacy` y `audit:backfill`. En una BD nueva la tabla se
 * crea, la migración de copiado no encuentra filas y esta la elimina.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('juego_auditoria');
    }

    public function down(): void
    {
        Schema::create('juego_auditoria', function (Blueprint $table) {
            $table->id();
            $table->foreignId('juego_id')->constrained('juegos')->onDelete('cascade');
            $table->foreignId('user_id')->constrained('users')->onDelete('cascade');
            $table->string('accion');
            $table->jsonb('cambios')->nullable();
            $table->timestamps();
        });
    }
};
