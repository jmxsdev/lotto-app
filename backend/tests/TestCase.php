<?php

namespace Tests;

use App\Models\Master;
use App\Models\Operador;
use App\Models\SuperMaster;
use App\Models\User;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /**
     * Devuelve la entidad master del usuario, creando el vínculo si falta.
     *
     * Los tests que construyen un master y una banca necesitan un
     * `masters.id` real para `bancas.master_id`; este helper mantiene el
     * escenario legible sin duplicar la creación del operador.
     */
    protected function masterEntityFor(User $user): Master
    {
        $operador = $user->operador;

        if ($operador?->entidad instanceof Master) {
            return $operador->entidad;
        }

        $super = SuperMaster::query()->first() ?? SuperMaster::factory()->create();

        $master = Master::factory()->create([
            'super_master_id' => $super->id,
            'name' => $user->name,
        ]);

        Operador::query()->updateOrCreate(
            ['user_id' => $user->id],
            [
                'entidad_tipo' => 'master',
                'entidad_id' => $master->id,
                'active' => true,
            ],
        );

        $user->unsetRelation('operador');

        return $master;
    }
}
