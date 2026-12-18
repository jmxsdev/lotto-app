<?php

namespace Database\Factories;

use App\Models\Operador;
use App\Models\Taquilla;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use WeakMap;

/**
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    /**
     * Claves con las que los fixtures declaran a qué entidad del árbol
     * pertenece un usuario. Ya no son columnas de `users`: se traducen al
     * operador activo de la entidad más profunda declarada.
     *
     * @var array<int, string>
     */
    private const VINCULOS_DE_ENTIDAD = ['taquilla_id', 'agencia_id', 'grupo_id', 'banca_id'];

    /**
     * Vínculos declarados por fixture, pendientes de traducir a operador.
     *
     * @var WeakMap<User, array<string, mixed>>|null
     */
    private static ?WeakMap $vinculosPendientes = null;

    /**
     * The current password being used by the factory.
     */
    protected static ?string $password;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => $this->faker->name(),
            'email' => $this->faker->unique()->safeEmail(),
            'email_verified_at' => now(),
            'password' => bcrypt('password'),
            'active' => true,
            'remember_token' => Str::random(10),
        ];
    }

    /**
     * El usuario se crea sin columnas de vínculo: su ámbito vive en el
     * operador activo de la entidad que el fixture declare.
     */
    public function newModel(array $attributes = [])
    {
        $vinculos = array_filter(
            Arr::only($attributes, self::VINCULOS_DE_ENTIDAD),
            static fn (mixed $valor): bool => $valor !== null,
        );

        $model = parent::newModel(Arr::except($attributes, self::VINCULOS_DE_ENTIDAD));

        if ($vinculos !== []) {
            $this->vinculosPendientes()[$model] = $vinculos;
        }

        return $model;
    }

    /**
     * Traduce los vínculos declarados por el fixture al operador activo de la
     * entidad más profunda. Una entidad que ya tiene operador activo rechaza
     * al segundo usuario, igual que el alta por HTTP.
     */
    public function configure(): static
    {
        return $this->afterCreating(function (User $user): void {
            $vinculos = $this->vinculosPendientes()[$user] ?? [];

            if ($vinculos === []) {
                return;
            }

            $tipo = $this->tipoDeEntidadMasProfunda($vinculos);

            Operador::query()->create([
                'user_id' => $user->id,
                'entidad_tipo' => $tipo,
                'entidad_id' => (int) $vinculos[$tipo.'_id'],
                'active' => true,
            ]);

            $user->unsetRelation('operador');
        });
    }

    /**
     * Usuario rol taquilla vinculado a una taquilla y su local (agencia).
     */
    public function forAgencia(?Taquilla $taquilla = null): static
    {
        return $this->state(function (array $attributes) use ($taquilla) {
            $taquilla = $taquilla ?? Taquilla::factory()->forAgencia()->create();

            return [
                'taquilla_id' => $taquilla->id,
                'grupo_id' => $taquilla->grupo_id,
                'banca_id' => $taquilla->grupo->banca_id,
                'agencia_id' => $taquilla->agencia_id,
            ];
        })->withRole('taquilla');
    }

    /**
     * Asigna exactamente un rol Spatie después de crear el usuario.
     */
    public function withRole(string $role): static
    {
        return $this->afterCreating(fn (User $user) => $user->syncRoles([$role]));
    }

    /**
     * Indicate that the model's email address should be unverified.
     */
    public function unverified(): static
    {
        return $this->state(fn (array $attributes) => [
            'email_verified_at' => null,
        ]);
    }

    /**
     * @param  array<string, mixed>  $vinculos
     */
    private function tipoDeEntidadMasProfunda(array $vinculos): string
    {
        foreach (self::VINCULOS_DE_ENTIDAD as $columna) {
            if (array_key_exists($columna, $vinculos)) {
                return substr($columna, 0, -3);
            }
        }

        return 'banca';
    }

    /**
     * @return WeakMap<User, array<string, mixed>>
     */
    private function vinculosPendientes(): WeakMap
    {
        return self::$vinculosPendientes ??= new WeakMap;
    }
}
