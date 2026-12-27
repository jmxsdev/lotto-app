<?php

namespace Database\Seeders;

use App\Models\Agencia;
use App\Models\Banca;
use App\Models\Grupo;
use App\Models\Master;
use App\Models\Operador;
use App\Models\SuperMaster;
use App\Models\Taquilla;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class UsersSeeder extends Seeder
{
    public function run(): void
    {
        // Super Master
        $super = User::create([
            'name' => 'Super Master',
            'email' => 'super@lotto.com',
            'password' => Hash::make(env('SEEDER_PASSWORD', 'password')),
            'active' => true,
        ]);
        $super->assignRole('super_master');

        // Master (ejemplo) — creado por el super_master
        $master = User::create([
            'created_by' => $super->id,
            'name' => 'Master Test',
            'email' => 'master@lotto.com',
            'password' => Hash::make(env('SEEDER_PASSWORD', 'password')),
            'active' => true,
        ]);
        $master->assignRole('master');

        // Entidades raíz del seed: la banca necesita un master_id válido
        // antes de que corra EntidadesRaizSeeder.
        $superEntity = SuperMaster::updateOrCreate(
            ['code' => 'SM-'.$super->id],
            [
                'name' => $super->name,
                'active' => true,
                'created_by' => null,
            ],
        );

        $masterEntity = Master::updateOrCreate(
            [
                'super_master_id' => $superEntity->id,
                'code' => 'M-'.$master->id,
            ],
            [
                'name' => $master->name,
                'active' => true,
                'created_by' => $super->id,
            ],
        );

        // Banca (necesitamos una banca existente, la creamos antes)
        $banca = Banca::create([
            'name' => 'Banca Test',
            'code' => 'BT001',
            'created_by' => $super->id,
            'master_id' => $masterEntity->id,
        ]);
        $bancaUser = User::create([
            'created_by' => $master->id,
            'name' => 'Banca User',
            'email' => 'banca@lotto.com',
            'password' => Hash::make(env('SEEDER_PASSWORD', 'password')),
            'active' => true,
        ]);
        $bancaUser->assignRole('banca');
        $this->vincularOperador($bancaUser, 'banca', $banca->id);

        // Grupo (necesitamos un grupo)
        $grupo = Grupo::create([
            'name' => 'Grupo Test',
            'code' => 'GT001',
            'banca_id' => $banca->id,
            'created_by' => $super->id,
        ]);
        $grupoUser = User::create([
            'created_by' => $bancaUser->id,
            'name' => 'Grupo User',
            'email' => 'grupo@lotto.com',
            'password' => Hash::make(env('SEEDER_PASSWORD', 'password')),
            'active' => true,
        ]);
        $grupoUser->assignRole('grupo');
        $this->vincularOperador($grupoUser, 'grupo', $grupo->id);

        // Agencia (local físico) del Grupo Test: toda taquilla sembrada
        // cuelga de este local.
        $agencia = Agencia::create([
            'name' => 'Local Test',
            'code' => 'LT001',
            'grupo_id' => $grupo->id,
            'active' => true,
            'created_by' => $super->id,
        ]);

        // Taquilla normal (requiere activación manual)
        $taquilla = Taquilla::create([
            'name' => 'Taquilla Test',
            'code' => 'TT001',
            'grupo_id' => $grupo->id,
            'agencia_id' => $agencia->id,
            'activation_code' => 'ABCDE',
            'active' => false,
            'created_by' => $super->id,
        ]);
        $taquillaUser = User::create([
            'created_by' => $grupoUser->id,
            'name' => 'Taquilla User',
            'email' => 'taquilla@lotto.com',
            'password' => Hash::make(env('SEEDER_PASSWORD', 'password')),
            'active' => true,
        ]);
        $taquillaUser->assignRole('taquilla');
        $this->vincularOperador($taquillaUser, 'taquilla', $taquilla->id);

        // Taquilla DEMO (pre-activada para web/Vercel)
        $demoTaquilla = Taquilla::create([
            'name' => 'Taquilla Demo',
            'code' => 'DEMO01',
            'grupo_id' => $grupo->id,
            'agencia_id' => $agencia->id,
            'activation_code' => 'DEMO01',
            'mac_address' => '00:1A:2B:3C:4D:5E',
            'device_fingerprint' => 'demo-device-001',
            'active' => true,
            'created_by' => $super->id,
        ]);
        $demoUser = User::create([
            'created_by' => $grupoUser->id,
            'name' => 'Demo User',
            'email' => 'demo@lotto.com',
            'password' => Hash::make(env('SEEDER_PASSWORD', 'password')),
            'active' => true,
        ]);
        $demoUser->assignRole('taquilla');
        $this->vincularOperador($demoUser, 'taquilla', $demoTaquilla->id);

        // Usuario agencia demo del local sembrado arriba.
        $agenciaUser = User::create([
            'created_by' => $grupoUser->id,
            'name' => 'Agencia User',
            'email' => 'agencia@lotto.com',
            'password' => Hash::make(env('SEEDER_PASSWORD', 'password')),
            'active' => true,
        ]);
        $agenciaUser->assignRole('agencia');
        $this->vincularOperador($agenciaUser, 'agencia', $agencia->id);
    }

    /**
     * El ámbito de un usuario sembrado es su operador activo: la entidad del
     * árbol que opera.
     */
    private function vincularOperador(User $user, string $tipo, int $entidadId): void
    {
        Operador::updateOrCreate(
            ['user_id' => $user->id],
            [
                'entidad_tipo' => $tipo,
                'entidad_id' => $entidadId,
                'active' => true,
            ],
        );
    }
}
