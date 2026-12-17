<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Toda banca tiene master: `bancas.master_id` pasa a NOT NULL y su clave
 * foránea deja de poner la columna en null cuando se borra el master.
 *
 * No se editan las migraciones históricas (`add_master_id_to_bancas_table`
 * ni `switch_bancas_master_id_to_masters`): esta migración es posterior y se
 * aplica igual con `migrate` que con `migrate:fresh --seed`.
 *
 * `up()` y `down()` leen el estado real del esquema antes de cada paso (si la
 * columna existe, si admite null y qué claves foráneas la cubren). El DDL de
 * MySQL no es transaccional: si un paso falla a mitad, la migración queda sin
 * registrar y el esquema a medio aplicar. Con esas verificaciones el reintento
 * completa solo lo que falta en vez de volver a fallar, y `down()` también
 * puede revertir un estado parcial.
 *
 * Si quedan bancas sin master, aborta sin tocar el esquema: en
 * pre-producción la base se reconstruye con `migrate:fresh --seed`; en una
 * base con datos hay que asignar un master a esas bancas antes de migrar.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->assertColumnaMasterIdExiste();
        $this->assertSinBancasSinMaster();

        $admiteNull = $this->masterIdAdmiteNull();
        $claves = $this->clavesForaneasDeMasterId();

        if (! $admiteNull && $this->clavesDeMastersConBorradoRestringido($claves)) {
            return;
        }

        $this->soltarClavesForaneasDeMasterId($claves);

        if ($admiteNull) {
            Schema::table('bancas', function (Blueprint $table): void {
                $table->unsignedBigInteger('master_id')->nullable(false)->change();
            });
        }

        Schema::table('bancas', function (Blueprint $table): void {
            $table->foreign('master_id')
                ->references('id')
                ->on('masters')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        $this->assertColumnaMasterIdExiste();

        $admiteNull = $this->masterIdAdmiteNull();
        $claves = $this->clavesForaneasDeMasterId();

        if ($admiteNull && $this->clavesDeMastersQueAnulanAlBorrar($claves)) {
            return;
        }

        $this->soltarClavesForaneasDeMasterId($claves);

        if (! $admiteNull) {
            Schema::table('bancas', function (Blueprint $table): void {
                $table->unsignedBigInteger('master_id')->nullable()->change();
            });
        }

        Schema::table('bancas', function (Blueprint $table): void {
            $table->foreign('master_id')
                ->references('id')
                ->on('masters')
                ->nullOnDelete();
        });
    }

    private function assertColumnaMasterIdExiste(): void
    {
        if (! Schema::hasColumn('bancas', 'master_id')) {
            throw new RuntimeException(
                'La columna bancas.master_id no existe; esta migración parte del esquema dejado '
                .'por las migraciones anteriores. Revisa el estado de la base antes de continuar.'
            );
        }
    }

    private function assertSinBancasSinMaster(): void
    {
        $sinMaster = DB::table('bancas')->whereNull('master_id')->count();

        if ($sinMaster > 0) {
            throw new RuntimeException(
                "No se puede exigir master_id NOT NULL: {$sinMaster} banca(s) no tienen master. "
                .'En pre-producción, reconstruye la base con `php artisan migrate:fresh --seed`; '
                .'en una base con datos, asigna un master a esas bancas antes de ejecutar esta migración.'
            );
        }
    }

    private function masterIdAdmiteNull(): bool
    {
        $columna = collect(Schema::getColumns('bancas'))
            ->first(fn (array $columna): bool => $columna['name'] === 'master_id');

        return (bool) ($columna['nullable'] ?? false);
    }

    /**
     * Claves foráneas declaradas sobre `bancas.master_id`.
     *
     * @return array<int, array<string, mixed>>
     */
    private function clavesForaneasDeMasterId(): array
    {
        return collect(Schema::getForeignKeys('bancas'))
            ->filter(fn (array $clave): bool => in_array('master_id', $clave['columns'] ?? [], true))
            ->values()
            ->all();
    }

    /**
     * @param  array<int, array<string, mixed>>  $claves
     */
    private function clavesDeMastersConBorradoRestringido(array $claves): bool
    {
        return count($claves) === 1
            && ($claves[0]['foreign_table'] ?? null) === 'masters'
            && ($claves[0]['on_delete'] ?? null) === 'restrict';
    }

    /**
     * @param  array<int, array<string, mixed>>  $claves
     */
    private function clavesDeMastersQueAnulanAlBorrar(array $claves): bool
    {
        return count($claves) === 1
            && ($claves[0]['foreign_table'] ?? null) === 'masters'
            && ($claves[0]['on_delete'] ?? null) === 'set null';
    }

    /**
     * @param  array<int, array<string, mixed>>  $claves
     */
    private function soltarClavesForaneasDeMasterId(array $claves): void
    {
        foreach ($claves as $clave) {
            Schema::table('bancas', function (Blueprint $table) use ($clave): void {
                $table->dropForeign($clave['name']);
            });
        }
    }
};
