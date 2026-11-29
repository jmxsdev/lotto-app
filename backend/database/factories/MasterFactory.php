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
    protected $model = Master::class;

    public function definition(): array
    {
        return [
            'super_master_id' => SuperMaster::factory(),
            'name' => $this->faker->company(),
            'code' => $this->faker->unique()->bothify('M###'),
            'active' => true,
        ];
    }
}
