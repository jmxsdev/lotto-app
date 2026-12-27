<?php

namespace Database\Factories;

use App\Models\Agencia;
use App\Models\Grupo;
use App\Models\Taquilla;
use Illuminate\Database\Eloquent\Factories\Factory;

class TaquillaFactory extends Factory
{
    public function definition(): array
    {
        return [
            'name' => $this->faker->unique()->word().' Taquilla',
            'code' => $this->faker->unique()->bothify('T###'),
            'grupo_id' => Grupo::factory(), // crea un grupo automáticamente si no se pasa
            // Sin local explícito, configure() asigna el local del grupo:
            // una taquilla sin agencia no debe poder fabricarse.
            'agencia_id' => null,
            'mac_address' => $this->faker->macAddress,
            'activation_code' => $this->faker->unique()->bothify('AC###'),
            'active' => true,
            'last_connection_at' => null,
        ];
    }

    /**
     * Si la definición termina sin agencia_id, se asigna el local del
     * grupo de la taquilla (se crea si el grupo no tiene ninguno). Si se
     * pasó una agencia de otro grupo, manda la agencia: el grupo de la
     * taquilla pasa a ser el de su local.
     */
    public function configure(): static
    {
        return $this->afterMaking(function (Taquilla $taquilla): void {
            if ($taquilla->agencia_id !== null) {
                $agencia = Agencia::find($taquilla->agencia_id);

                if ($agencia !== null) {
                    $taquilla->grupo_id = $agencia->grupo_id;
                }

                return;
            }

            $taquilla->agencia_id = Agencia::firstOrCreate(
                ['grupo_id' => $taquilla->grupo_id],
                ['name' => 'Local Test', 'code' => 'AG-'.strtoupper(uniqid()), 'active' => true],
            )->id;
        });
    }

    /**
     * Vincula la taquilla a un local (agencia). Si no se pasa, crea uno
     * para el grupo de la taquilla (1 local por grupo en tests).
     */
    public function forAgencia(?Agencia $agencia = null): static
    {
        return $this->state(function (array $attributes) use ($agencia) {
            $grupoId = $attributes['grupo_id'] ?? Grupo::factory()->create()->id;
            $agencia = $agencia ?? Agencia::firstOrCreate(
                ['grupo_id' => $grupoId],
                ['name' => 'Local Test', 'code' => 'AG-'.strtoupper(uniqid())]
            );

            return [
                'agencia_id' => $agencia->id,
                'grupo_id' => $agencia->grupo_id,
            ];
        });
    }
}
