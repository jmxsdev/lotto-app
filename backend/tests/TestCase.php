<?php

namespace Tests;

use App\Models\Agencia;
use App\Models\Banca;
use App\Models\ClaveOperativa;
use App\Models\ConfiguracionEntidad;
use App\Models\Grupo;
use App\Models\Master;
use App\Models\Operador;
use App\Models\PerfilEntidadRegistro;
use App\Models\SuperMaster;
use App\Models\Taquilla;
use App\Models\User;
use Database\Factories\MasterFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Hash;
use InvalidArgumentException;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        MasterFactory::$defaultSuperMasterId = null;

    }

    /**
     * Devuelve la entidad master del usuario, creando el vínculo si falta.
     *
     * Los tests que construyen un master y una banca necesitan un
     * `masters.id` real para `bancas.master_id`; este helper mantiene el
     * escenario legible sin duplicar la creación del operador.
     */
    /**
     * Devuelve la entidad super_master del usuario, creando el vínculo si
     * falta. D-02 exige un operador activo para que el super tenga árbol.
     */
    protected function superEntityFor(User $user): SuperMaster
    {
        $operador = $user->operador;

        if ($operador?->entidad instanceof SuperMaster) {
            MasterFactory::$defaultSuperMasterId = $operador->entidad->id;

            return $operador->entidad;
        }

        $super = SuperMaster::factory()->create([
            'name' => $user->name,
        ]);

        MasterFactory::$defaultSuperMasterId = $super->id;

        Operador::query()->updateOrCreate(
            ['user_id' => $user->id],
            [
                'entidad_tipo' => 'super_master',
                'entidad_id' => $super->id,
                'active' => true,
            ],
        );

        $user->unsetRelation('operador');

        return $super;
    }

    protected function configurarClaveCierreAncestro(
        Taquilla $taquilla,
        string $clave,
        string $tipo = 'cierre_caja',
        string $nivel = 'banca',
    ): void {
        $taquilla->loadMissing('agencia', 'grupo.banca.master.superMaster');

        $entidad = match ($nivel) {
            'agencia' => $taquilla->agencia,
            'grupo' => $taquilla->grupo,
            'banca' => $taquilla->grupo?->banca,
            'master' => $taquilla->grupo?->banca?->master,
            'super_master' => $taquilla->grupo?->banca?->master?->superMaster,
            default => null,
        };

        if ($entidad === null) {
            throw new \RuntimeException("No se encontró la entidad {$nivel} para la taquilla {$taquilla->code}.");
        }

        $this->configurarClaveEntidad($nivel, (int) $entidad->id, $clave, $tipo);
    }

    protected function configurarClaveEntidad(string $tipoEntidad, int $entidadId, string $clave, string $tipo = 'cierre_caja'): void
    {
        ClaveOperativa::updateOrCreate(
            [
                'entidad_tipo' => $tipoEntidad,
                'entidad_id' => $entidadId,
                'tipo' => $tipo,
            ],
            [
                'hash' => Hash::make($clave),
                'activa' => true,
            ],
        );
    }

    /**
     * Crea o actualiza overrides de configuración de una entidad en la tabla
     * canónica (sustituye las antiguas columnas de banca/grupo/taquilla).
     *
     * @param  array<string, mixed>  $valores
     */
    protected function definirConfiguracion(Model $entidad, array $valores): void
    {
        $tipo = $this->tipoDeEntidad($entidad);

        foreach ($valores as $clave => $valor) {
            ConfiguracionEntidad::updateOrCreate(
                [
                    'entidad_tipo' => $tipo,
                    'entidad_id' => (int) $entidad->getKey(),
                    'clave' => $clave,
                ],
                ['valor' => $valor],
            );
        }

        $entidad->unsetRelation('configuracionesEntidad');
    }

    /**
     * Crea o actualiza la ficha de contacto/fiscal de una entidad en la tabla
     * canónica (sustituye las antiguas columnas de perfil).
     *
     * @param  array<string, mixed>  $contacto
     * @param  array<string, mixed>  $fiscal
     */
    protected function definirPerfil(Model $entidad, array $contacto = [], array $fiscal = []): void
    {
        $tipo = $this->tipoDeEntidad($entidad);

        PerfilEntidadRegistro::updateOrCreate(
            [
                'entidad_tipo' => $tipo,
                'entidad_id' => (int) $entidad->getKey(),
            ],
            [
                'contacto' => array_merge([
                    'email' => null,
                    'telefono' => null,
                    'direccion' => null,
                    'estado' => null,
                    'municipio' => null,
                ], $contacto),
                'fiscal' => array_merge([
                    'rif' => null,
                    'razon_social' => null,
                    'direccion_fiscal' => null,
                    'pais' => null,
                    'regimen_fiscal' => null,
                ], $fiscal),
            ],
        );

        $entidad->unsetRelation('perfilEntidad');
    }

    protected function tipoDeEntidad(Model $entidad): string
    {
        return match (true) {
            $entidad instanceof SuperMaster => 'super_master',
            $entidad instanceof Master => 'master',
            $entidad instanceof Banca => 'banca',
            $entidad instanceof Grupo => 'grupo',
            $entidad instanceof Agencia => 'agencia',
            $entidad instanceof Taquilla => 'taquilla',
            default => throw new InvalidArgumentException('Entidad no reconocida.'),
        };
    }

    protected function masterIdParaSuper(): int
    {
        $super = User::where('email', 'super@lotto.com')->firstOrFail();
        $entidad = $super->operador?->entidad ?? $this->superEntityFor($super);

        return (int) Master::query()
            ->where('super_master_id', $entidad->id)
            ->value('id');
    }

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

    /**
     * Master de un árbol propio (su super_master es nuevo), para fixtures que
     * necesitan una banca fuera del alcance de los usuarios sembrados.
     *
     * Toda banca tiene master: no existe la banca sin master, así que los
     * fixtures que antes persistían `master_id` nulo ahora cuelgan de un
     * árbol ajeno al del actor.
     */
    protected function masterAjenoId(): int
    {
        return (int) Master::factory()->create([
            'super_master_id' => SuperMaster::factory(),
        ])->id;
    }
}
