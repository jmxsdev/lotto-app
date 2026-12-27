<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Toda taquilla tiene local: `taquillas.agencia_id` pasa a NOT NULL y su
 * clave foránea deja de poner la columna en null cuando se borra la agencia.
 *
 * No se edita la migración histórica que agregó la columna
 * (`add_agencia_id_to_taquillas_table`): esta migración es posterior y se
 * aplica igual con `migrate` que con `migrate:fresh --seed`.
 *
 * `up()` y `down()` leen el estado real del esquema antes de cada paso (si la
 * columna existe, si admite null y qué claves foráneas la cubren). El DDL de
 * MySQL no es transaccional: si un paso falla a mitad, la migración queda sin
 * registrar y el esquema a medio aplicar. Con esas verificaciones el reintento
 * completa solo lo que falta en vez de volver a fallar, y `down()` también
 * puede revertir un estado parcial.
 *
 * Si quedan taquillas sin agencia, aborta sin tocar el esquema: en
 * pre-producción la base se reconstruye con `migrate:fresh --seed`; en una
 * base con datos hay que asignar un local a esas taquillas antes de migrar.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->assertColumnaAgenciaIdExiste();
        $this->assertSinTaquillasSinAgencia();

        $admiteNull = $this->agenciaIdAdmiteNull();
        $claves = $this->clavesForaneasDeAgenciaId();

        if (! $admiteNull && $this->clavesDeAgenciasConBorradoRestringido($claves)) {
            return;
        }

        $this->soltarClavesForaneasDeAgenciaId($claves);

        if ($admiteNull) {
            Schema::table('taquillas', function (Blueprint $table): void {
                $table->unsignedBigInteger('agencia_id')->nullable(false)->change();
            });
        }

        Schema::table('taquillas', function (Blueprint $table): void {
            $table->foreign('agencia_id')
                ->references('id')
                ->on('agencias')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        $this->assertColumnaAgenciaIdExiste();

        $admiteNull = $this->agenciaIdAdmiteNull();
        $claves = $this->clavesForaneasDeAgenciaId();

        if ($admiteNull && $this->clavesDeAgenciasQueAnulanAlBorrar($claves)) {
            return;
        }

        $this->soltarClavesForaneasDeAgenciaId($claves);

        if (! $admiteNull) {
            Schema::table('taquillas', function (Blueprint $table): void {
                $table->unsignedBigInteger('agencia_id')->nullable()->change();
            });
        }

        Schema::table('taquillas', function (Blueprint $table): void {
            $table->foreign('agencia_id')
                ->references('id')
                ->on('agencias')
                ->nullOnDelete();
        });
    }

    private function assertColumnaAgenciaIdExiste(): void
    {
        if (! Schema::hasColumn('taquillas', 'agencia_id')) {
            throw new RuntimeException(
                'La columna taquillas.agencia_id no existe; esta migración parte del esquema dejado '
                .'por las migraciones anteriores. Revisa el estado de la base antes de continuar.'
            );
        }
    }

    private function assertSinTaquillasSinAgencia(): void
    {
        $sinAgencia = DB::table('taquillas')->whereNull('agencia_id')->count();

        if ($sinAgencia > 0) {
            throw new RuntimeException(
                "No se puede exigir agencia_id NOT NULL: {$sinAgencia} taquilla(s) no tienen agencia. "
                .'En pre-producción, reconstruye la base con `php artisan migrate:fresh --seed`; '
                .'en una base con datos, asigna un local a esas taquillas antes de ejecutar esta migración.'
            );
        }
    }

    private function agenciaIdAdmiteNull(): bool
    {
        $columna = collect(Schema::getColumns('taquillas'))
            ->first(fn (array $columna): bool => $columna['name'] === 'agencia_id');

        return (bool) ($columna['nullable'] ?? false);
    }

    /**
     * Claves foráneas declaradas sobre `taquillas.agencia_id`.
     *
     * @return array<int, array<string, mixed>>
     */
    private function clavesForaneasDeAgenciaId(): array
    {
        return collect(Schema::getForeignKeys('taquillas'))
            ->filter(fn (array $clave): bool => in_array('agencia_id', $clave['columns'] ?? [], true))
            ->values()
            ->all();
    }

    /**
     * @param  array<int, array<string, mixed>>  $claves
     */
    private function clavesDeAgenciasConBorradoRestringido(array $claves): bool
    {
        return count($claves) === 1
            && ($claves[0]['foreign_table'] ?? null) === 'agencias'
            && ($claves[0]['on_delete'] ?? null) === 'restrict';
    }

    /**
     * @param  array<int, array<string, mixed>>  $claves
     */
    private function clavesDeAgenciasQueAnulanAlBorrar(array $claves): bool
    {
        return count($claves) === 1
            && ($claves[0]['foreign_table'] ?? null) === 'agencias'
            && ($claves[0]['on_delete'] ?? null) === 'set null';
    }

    /**
     * @param  array<int, array<string, mixed>>  $claves
     */
    private function soltarClavesForaneasDeAgenciaId(array $claves): void
    {
        foreach ($claves as $clave) {
            Schema::table('taquillas', function (Blueprint $table) use ($clave): void {
                $table->dropForeign($clave['name']);
            });
        }
    }
};
