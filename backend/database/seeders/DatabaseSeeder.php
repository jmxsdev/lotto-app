<?php

namespace Database\Seeders;

use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        $this->call([
            RolesAndPermissionsSeeder::class,
            UsersSeeder::class,
            EntidadesRaizSeeder::class,
            OperadoresSeeder::class,
            ExchangeRateSeeder::class,
            JuegoAnimalitosSeeder::class,
            TripleZuliaSeeder::class,
            LottoActivoRDSeeder::class,
            LottoActivoRDSDSeeder::class,
            MonjeMillonarioSeeder::class,
            TrioActivoSeeder::class,
            TripleCalienteSeeder::class,
            CazalotonSeeder::class,
            TripleChanceSeeder::class,
            ElArrejuntadoSeeder::class,
            ElGuacharitoSeeder::class,
            GuacharoActivoSeeder::class,
            LaGranjitaSeeder::class,
            LaRicachonaSeeder::class,
            LotoChaimaSeeder::class,
            MegaAnimal40Seeder::class,
            SelvaPlusSeeder::class,
            TripleTachiraSeeder::class,
            TripleFacilSeeder::class,
            TripleZamoranoSeeder::class,
            TiposJuegoSeeder::class,
        ]);
    }
}
