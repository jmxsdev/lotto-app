<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Cierres múltiples por día y cierre automático diario.
 *
 * - `created_by` pasa a nullable: la fila automática la crea el sistema, sin
 *   usuario. Se conserva la clave foránea a `users` con su acción de borrado
 *   vigente (`SET NULL`, fijada por el endurecimiento de evidencia de
 *   `2026_11_05_000004`): borrar un usuario nunca arrastra sus cierres. Solo
 *   cambia la nulabilidad.
 * - `origen` distingue el cierre manual del automático. Nace con `manual`
 *   como valor por defecto, que es el backfill de las filas existentes.
 * - `dia_cierre` es el día calendario que sella la fila automática (nula en
 *   las manuales) y el único compuesto `(taquilla_id, dia_cierre)` garantiza
 *   una sola fila automática por día y taquilla.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cierres_caja', function (Blueprint $table): void {
            $table->dropForeign(['created_by']);
        });

        Schema::table('cierres_caja', function (Blueprint $table): void {
            $table->unsignedBigInteger('created_by')->nullable()->change();
        });

        Schema::table('cierres_caja', function (Blueprint $table): void {
            $table->foreign('created_by')->references('id')->on('users')->nullOnDelete();
        });

        Schema::table('cierres_caja', function (Blueprint $table): void {
            $table->string('origen', 16)->default('manual')->after('created_by');
            $table->date('dia_cierre')->nullable()->after('origen');
        });

        DB::table('cierres_caja')->whereNull('origen')->update(['origen' => 'manual']);

        Schema::table('cierres_caja', function (Blueprint $table): void {
            $table->unique(['taquilla_id', 'dia_cierre']);
        });
    }

    public function down(): void
    {
        Schema::table('cierres_caja', function (Blueprint $table): void {
            $table->dropUnique(['taquilla_id', 'dia_cierre']);
        });

        Schema::table('cierres_caja', function (Blueprint $table): void {
            $table->dropColumn(['origen', 'dia_cierre']);
        });

        // Con filas automáticas (`created_by` nulo) la nulabilidad no puede
        // revertirse sin perder datos: se deja el esquema como está y la
        // foránea sigue con `SET NULL`.
        if (DB::table('cierres_caja')->whereNull('created_by')->exists()) {
            return;
        }

        Schema::table('cierres_caja', function (Blueprint $table): void {
            $table->dropForeign(['created_by']);
        });

        Schema::table('cierres_caja', function (Blueprint $table): void {
            $table->unsignedBigInteger('created_by')->nullable(false)->change();
        });

        Schema::table('cierres_caja', function (Blueprint $table): void {
            $table->foreign('created_by')->references('id')->on('users')->nullOnDelete();
        });
    }
};
