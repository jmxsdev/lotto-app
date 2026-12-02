<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Cambia la clave foránea de `bancas.master_id` de `users.id` a `masters.id`.
 *
 * La migración es idempotente: si la FK ya apunta a `masters`, no hace nada.
 * Antes de cambiar la FK verifica que todos los valores de `master_id` existan
 * en `masters`; si no, aborta para evitar un mapeo silencioso.
 *
 * En desarrollo, la forma prevista de aplicar este cambio es reconstruir la
 * base con `php artisan migrate:fresh --seed`. En una base con datos hay que
 * crear las entidades `masters` y remapear `bancas.master_id` antes de
 * ejecutar esta migración.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->assertMasterIdsExistInMasters();

        $referencedTable = $this->masterIdReferencedTable();

        if ($referencedTable === 'masters') {
            return;
        }

        if ($referencedTable !== null && $referencedTable !== 'users') {
            throw new RuntimeException(
                "La columna bancas.master_id tiene una clave foránea a '{$referencedTable}', "
                ."pero se esperaba 'users' (esquema anterior) o 'masters' (esquema nuevo). "
                .'Revisa el esquema antes de ejecutar esta migración.'
            );
        }

        if ($referencedTable === 'users') {
            Schema::table('bancas', function (Blueprint $table): void {
                $table->dropForeign(['master_id']);
            });
        }

        Schema::table('bancas', function (Blueprint $table): void {
            $table->foreign('master_id')
                ->references('id')
                ->on('masters')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        $referencedTable = $this->masterIdReferencedTable();

        if ($referencedTable === 'users') {
            return;
        }

        if ($referencedTable !== 'masters') {
            throw new RuntimeException(
                "La columna bancas.master_id no tiene la clave foránea esperada a 'masters'; "
                .'revisa el esquema antes de revertir esta migración.'
            );
        }

        if (DB::table('bancas')->whereNotNull('master_id')->exists()) {
            throw new RuntimeException(
                'No se puede revertir esta migración mientras existan bancas con master_id: '
                .'esos valores son ids de masters y no ids de users. Para volver al esquema '
                .'anterior en desarrollo, reconstruye la base con `php artisan migrate:fresh --seed` '
                .'o restaura un respaldo.'
            );
        }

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

    private function assertMasterIdsExistInMasters(): void
    {
        $orphans = DB::table('bancas')
            ->whereNotNull('master_id')
            ->whereNotIn('master_id', DB::table('masters')->select('id'))
            ->count();

        if ($orphans > 0) {
            throw new RuntimeException(
                'No se puede cambiar la clave foránea de bancas.master_id a masters.id: '
                ."{$orphans} banca(s) tienen un master_id que no existe en la tabla masters. "
                .'Los valores actuales parecen ser ids de usuarios del esquema anterior. '
                .'En desarrollo, reconstruye la base con `php artisan migrate:fresh --seed`; '
                .'en una base con datos, crea las entidades masters y remapea bancas.master_id '
                .'antes de ejecutar esta migración.'
            );
        }
    }

    private function masterIdReferencedTable(): ?string
    {
        $foreignKey = collect(Schema::getForeignKeys('bancas'))
            ->first(fn (array $foreignKey): bool => in_array('master_id', $foreignKey['columns'] ?? [], true));

        return $foreignKey['foreign_table'] ?? null;
    }
};
