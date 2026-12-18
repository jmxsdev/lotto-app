<?php

namespace Database\Seeders;

use App\Models\Master;
use App\Models\Operador;
use App\Models\SuperMaster;
use App\Models\User;
use Illuminate\Database\Seeder;

/**
 * Crea el vínculo operador → entidad raíz de los usuarios ya sembrados.
 *
 * Depende de `EntidadesRaizSeeder`: resuelve cada raíz por su código
 * determinista (`SM-{user_id}`) y cada master por `M-{user_id}`. Los usuarios
 * de negocio (banca, grupo, agencia, taquilla) ya nacen con su operador en
 * `UsersSeeder`, que es quien conoce la entidad que operan.
 */
class OperadoresSeeder extends Seeder
{
    public function run(): void
    {
        $users = User::query()->get();

        $superPorUsuario = [];

        foreach ($users as $user) {
            if ($user->primaryRole() !== 'super_master') {
                continue;
            }

            $super = SuperMaster::query()
                ->where('code', 'SM-'.$user->id)
                ->first();

            if ($super !== null) {
                $superPorUsuario[$user->id] = $super;
            }
        }

        if ($superPorUsuario === []) {
            return;
        }

        foreach ($users as $user) {
            $rol = $user->primaryRole();

            $entidadId = match ($rol) {
                'super_master' => isset($superPorUsuario[$user->id])
                    ? $superPorUsuario[$user->id]->id
                    : null,
                'master' => Master::query()
                    ->where('code', 'M-'.$user->id)
                    ->value('id'),
                default => null,
            };

            if ($entidadId === null) {
                continue;
            }

            Operador::updateOrCreate(
                ['user_id' => $user->id],
                [
                    'entidad_tipo' => $rol,
                    'entidad_id' => $entidadId,
                    'active' => true,
                ],
            );
        }
    }
}
