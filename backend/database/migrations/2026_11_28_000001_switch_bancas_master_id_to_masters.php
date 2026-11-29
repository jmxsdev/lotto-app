<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bancas', function (Blueprint $table): void {
            $table->dropForeign(['master_id']);
        });

        Schema::table('bancas', function (Blueprint $table): void {
            $table->foreign('master_id')
                ->references('id')
                ->on('masters')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('bancas', function (Blueprint $table): void {
            $table->dropForeign(['master_id']);
        });

        Schema::table('bancas', function (Blueprint $table): void {
            $table->foreign('master_id')
                ->references('id')
                ->on('users')
                ->nullOnDelete();
        });
    }
};
