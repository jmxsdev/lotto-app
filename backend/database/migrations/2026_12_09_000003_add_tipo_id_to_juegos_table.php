<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('juegos', function (Blueprint $table): void {
            $table->foreignId('tipo_id')
                ->nullable()
                ->after('type')
                ->constrained('tipos_juego')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('juegos', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('tipo_id');
        });
    }
};
