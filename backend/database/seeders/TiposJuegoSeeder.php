<?php

namespace Database\Seeders;

use App\Models\Juego;
use App\Models\TipoJuego;
use Illuminate\Database\Seeder;

/**
 * Siembra el catálogo base de tipos de juego.
 *
 * Un despliegue de apuestas deportivas agrega sus propios tipos (y su
 * `limites_schema`) sin tocar código.
 */
class TiposJuegoSeeder extends Seeder
{
    public function run(): void
    {
        $esquemaBase = [
            ['key' => 'limite_minimo', 'label' => 'Mínimo', 'type' => 'decimal'],
            ['key' => 'limite_maximo', 'label' => 'Máximo', 'type' => 'decimal'],
            [
                'key' => 'porcentaje_participacion',
                'label' => '% Participación',
                'type' => 'decimal',
                'source' => 'participaciones',
            ],
            ['key' => 'limite_tiempo', 'label' => 'Tiempo', 'type' => 'integer'],
        ];

        foreach ([
            'animalitos' => 'Animalitos',
            'tripletas' => 'Tripletas',
        ] as $codigo => $nombre) {
            TipoJuego::updateOrCreate(
                ['codigo' => $codigo],
                [
                    'nombre' => $nombre,
                    'activo' => true,
                    'limites_schema' => $esquemaBase,
                ],
            );
        }

        $porCodigo = TipoJuego::query()->pluck('id', 'codigo');

        Juego::query()
            ->whereNotNull('type')
            ->get()
            ->each(function (Juego $juego) use ($porCodigo): void {
                $tipoId = $porCodigo[$juego->type] ?? null;

                if ($tipoId !== null && $juego->tipo_id === null) {
                    $juego->update(['tipo_id' => $tipoId]);
                }
            });
    }
}
