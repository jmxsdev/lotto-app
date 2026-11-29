<?php

namespace Database\Factories;

use App\Models\Master;
use Illuminate\Database\Eloquent\Factories\Factory;

class BancaFactory extends Factory
{
    public function definition(): array
    {
        return [
            'name' => $this->faker->company,
            'code' => $this->faker->unique()->bothify('BC###'),
            'active' => true,
            'master_id' => Master::factory(),
        ];
    }
}
