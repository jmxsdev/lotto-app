<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * D-06 — índices de lectura de auditoría por nivel.
 *
 * `banca_id` ya tiene índice en la tabla original; faltan las columnas
 * denormalizadas de grupo, agencia y taquilla para que el filtro por nivel
 * no degrade la consulta.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('audit_events', function (Blueprint $table): void {
            $table->index(['grupo_id', 'occurred_at']);
            $table->index(['agencia_id', 'occurred_at']);
            $table->index(['taquilla_id', 'occurred_at']);
        });
    }

    public function down(): void
    {
        Schema::table('audit_events', function (Blueprint $table): void {
            $table->dropIndex(['grupo_id', 'occurred_at']);
            $table->dropIndex(['agencia_id', 'occurred_at']);
            $table->dropIndex(['taquilla_id', 'occurred_at']);
        });
    }
};
