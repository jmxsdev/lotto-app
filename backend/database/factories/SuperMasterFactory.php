<?php

namespace Database\Factories;

use App\Models\SuperMaster;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SuperMaster>
 */
class SuperMasterFactory extends Factory
{
    protected $model = SuperMaster::class;

    public function definition(): array
    {
        return [
            'name' => $this->faker->company(),
            'code' => $this->faker->unique()->bothify('SM###'),
            'active' => true,
        ];
    }
}
