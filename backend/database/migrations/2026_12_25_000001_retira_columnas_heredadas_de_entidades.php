<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Retira las columnas heredadas de configuración y perfil de las entidades.
 *
 * La fuente única son `configuraciones_entidad` (overrides de monedas,
 * vigencia y tiempo de eliminación) y `perfiles_entidad` (contacto y ficha
 * fiscal). El despliegue parte de una base vacía; no hay datos previos que
 * trasladar.
 */
return new class extends Migration
{
    /**
     * @var array<string, array<int, string>>
     */
    private const COLUMNAS_POR_TABLA = [
        'bancas' => [
            'monedas_permitidas', 'vigencia_premios', 'tiempo_eliminacion',
            'rif', 'email', 'telefono', 'direccion', 'estado', 'municipio',
        ],
        'grupos' => [
            'monedas_permitidas', 'vigencia_premios', 'tiempo_eliminacion',
            'rif', 'email', 'telefono', 'direccion', 'estado', 'municipio',
        ],
        'taquillas' => [
            'vigencia_premios', 'tiempo_eliminacion',
            'rif', 'email', 'telefono', 'direccion', 'estado', 'municipio',
        ],
        'agencias' => [
            'rif', 'email', 'telefono', 'direccion', 'estado', 'municipio',
        ],
    ];

    public function up(): void
    {
        foreach (self::COLUMNAS_POR_TABLA as $tabla => $columnas) {
            $existentes = array_values(array_filter(
                $columnas,
                static fn (string $columna): bool => Schema::hasColumn($tabla, $columna),
            ));

            if ($existentes === []) {
                continue;
            }

            Schema::table($tabla, function (Blueprint $table) use ($existentes): void {
                $table->dropColumn($existentes);
            });
        }
    }

    public function down(): void
    {
        foreach (self::COLUMNAS_POR_TABLA as $tabla => $columnas) {
            Schema::table($tabla, function (Blueprint $table) use ($columnas): void {
                if (in_array('monedas_permitidas', $columnas, true)) {
                    $table->jsonb('monedas_permitidas')->nullable();
                }

                if (in_array('vigencia_premios', $columnas, true)) {
                    $table->integer('vigencia_premios')->nullable();
                }

                if (in_array('tiempo_eliminacion', $columnas, true)) {
                    $table->integer('tiempo_eliminacion')->nullable();
                }

                $table->string('rif')->nullable();
                $table->string('email')->nullable();
                $table->string('telefono')->nullable();
                $table->string('direccion')->nullable();
                $table->string('estado')->nullable();
                $table->string('municipio')->nullable();
            });
        }
    }
};
