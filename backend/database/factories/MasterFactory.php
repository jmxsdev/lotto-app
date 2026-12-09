<?php

namespace Database\Factories;

use App\Models\Master;
use App\Models\SuperMaster;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Master>
 */
class MasterFactory extends Factory
{
    /**
     * Super por defecto para los masters creados sin `super_master_id`.
     *
     * Los tests que necesitan un árbol concreto llaman a
     * `TestCase::superEntityFor()`; el factory reutiliza ese super para que
     * las entidades creadas después cuelguen del mismo árbol.
     */
    public static ?int $defaultSuperMasterId = null;

    protected $model = Master::class;

    public function definition(): array
    {
        return [
            'super_master_id' => static::$defaultSuperMasterId ?? SuperMaster::factory(),
            'name' => $this->faker->company(),
            'code' => $this->faker->unique()->bothify('M###'),
            'active' => true,
        ];
    }
}
