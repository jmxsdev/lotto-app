<?php

namespace Tests\Concerns;

use App\Models\Agencia;
use App\Models\Banca;
use App\Models\Grupo;
use App\Models\Master;
use App\Models\Operador;
use App\Models\SuperMaster;
use App\Models\SystemAdmin;
use App\Models\Taquilla;
use App\Models\User;
use Spatie\Permission\Models\Role;

/**
 * Escenarios compartidos del principal de sistema.
 *
 * El principal se representa como el actor real: usuario con el rol Spatie
 * único `system_admin` y su fila en `system_admins`. Los árboles de negocio se
 * construyen completos (super → master → banca → grupo → agencia → taquilla) y
 * son independientes entre sí, para que «dos árboles distintos» sea una
 * diferencia real de alcance y no un accidente del fixture.
 */
trait EscenariosDeAlcanceGlobal
{
    protected function principalDeSistema(string $email = 'principal-de-sistema@lotto.com'): User
    {
        Role::firstOrCreate(['name' => 'system_admin', 'guard_name' => 'api']);

        $usuario = User::factory()->withRole('system_admin')->create([
            'name' => 'Principal de Sistema',
            'email' => $email,
            'active' => true,
        ]);

        SystemAdmin::query()->create(['user_id' => $usuario->id]);

        return $usuario;
    }

    /**
     * @return array{super: SuperMaster, master: Master, banca: Banca, grupo: Grupo, agencia: Agencia, taquilla: Taquilla}
     */
    protected function arbol(string $sufijo): array
    {
        $super = SuperMaster::factory()->create([
            'name' => 'Super '.$sufijo,
            'code' => 'SM-'.$sufijo,
        ]);

        $master = Master::factory()->create([
            'super_master_id' => $super->id,
            'name' => 'Master '.$sufijo,
            'code' => 'M-'.$sufijo,
        ]);

        $banca = Banca::factory()->create([
            'master_id' => $master->id,
            'name' => 'Banca '.$sufijo,
            'code' => 'BC-'.$sufijo,
        ]);

        $grupo = Grupo::factory()->create([
            'banca_id' => $banca->id,
            'name' => 'Grupo '.$sufijo,
            'code' => 'GP-'.$sufijo,
        ]);

        $agencia = Agencia::factory()->create([
            'grupo_id' => $grupo->id,
            'name' => 'Agencia '.$sufijo,
            'code' => 'AG-'.$sufijo,
        ]);

        $taquilla = Taquilla::factory()->create([
            'grupo_id' => $grupo->id,
            'agencia_id' => $agencia->id,
            'name' => 'Taquilla '.$sufijo,
            'code' => 'TQ-'.$sufijo,
            'device_fingerprint' => 'huella-'.$sufijo,
        ]);

        return compact('super', 'master', 'banca', 'grupo', 'agencia', 'taquilla');
    }

    /**
     * Usuario de negocio con su rol y sus vínculos de entidad en `users`.
     *
     * @param  array<string, mixed>  $vinculos
     */
    protected function usuarioDeNegocio(string $rol, string $email, array $vinculos = []): User
    {
        return User::factory()->withRole($rol)->create(array_merge([
            'name' => ucfirst($rol).' '.$email,
            'email' => $email,
            'active' => true,
        ], $vinculos));
    }

    /**
     * Operador activo de una entidad del árbol (super o master).
     */
    protected function vincularOperador(User $usuario, string $tipo, int $entidadId): void
    {
        Operador::query()->create([
            'user_id' => $usuario->id,
            'entidad_tipo' => $tipo,
            'entidad_id' => $entidadId,
            'active' => true,
        ]);

        $usuario->unsetRelation('operador');
    }
}
