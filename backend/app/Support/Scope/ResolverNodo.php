<?php

namespace App\Support\Scope;

use App\Models\Agencia;
use App\Models\Banca;
use App\Models\Grupo;
use App\Models\Master;
use App\Models\SuperMaster;
use App\Models\Taquilla;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Lotto\Kernel\Identidad\Domain\Nivel;
use Lotto\Kernel\Jerarquia\Domain\CadenaJerarquica;
use Lotto\Kernel\Jerarquia\Domain\NodoId;
use Lotto\Kernel\Jerarquia\Domain\NodoJerarquico;

/**
 * Traduce una entidad Eloquent (o el usuario que la opera) a un
 * `NodoJerarquico` con su cadena de ancestros.
 *
 * Devuelve null cuando la entidad no tiene la cadena completa (por ejemplo,
 * una banca sin master o una taquilla sin agencia): el llamador puede usar el
 * fallback legacy mientras dure el strangler.
 */
final class ResolverNodo
{
    public function paraUsuario(User $user): ?NodoJerarquico
    {
        $entidad = $user->operador?->entidad;

        if ($entidad instanceof Model) {
            return $this->paraEntidad($entidad);
        }

        return match ($user->primaryRole()) {
            'banca' => $user->banca !== null ? $this->paraBanca($user->banca) : null,
            'grupo' => $user->grupo !== null ? $this->paraGrupo($user->grupo) : null,
            'agencia' => $user->agencia !== null ? $this->paraAgencia($user->agencia) : null,
            'taquilla' => $user->taquilla !== null ? $this->paraTaquilla($user->taquilla) : null,
            default => null,
        };
    }

    public function paraEntidad(Model $entidad): ?NodoJerarquico
    {
        return match (true) {
            $entidad instanceof SuperMaster => $this->paraSuperMaster($entidad),
            $entidad instanceof Master => $this->paraMaster($entidad),
            $entidad instanceof Banca => $this->paraBanca($entidad),
            $entidad instanceof Grupo => $this->paraGrupo($entidad),
            $entidad instanceof Agencia => $this->paraAgencia($entidad),
            $entidad instanceof Taquilla => $this->paraTaquilla($entidad),
            default => null,
        };
    }

    private function paraSuperMaster(SuperMaster $super): NodoJerarquico
    {
        return new NodoJerarquico(new NodoId(Nivel::SuperMaster, $super->id));
    }

    private function paraMaster(Master $master): ?NodoJerarquico
    {
        $super = $master->superMaster;

        if ($super === null) {
            return null;
        }

        $superId = new NodoId(Nivel::SuperMaster, $super->id);

        return new NodoJerarquico(
            new NodoId(Nivel::Master, $master->id),
            $superId,
            true,
            new CadenaJerarquica([$superId]),
        );
    }

    private function paraBanca(Banca $banca): ?NodoJerarquico
    {
        $master = $banca->master;
        $super = $master?->superMaster;

        if ($master === null || $super === null) {
            return null;
        }

        $superId = new NodoId(Nivel::SuperMaster, $super->id);
        $masterId = new NodoId(Nivel::Master, $master->id);

        return new NodoJerarquico(
            new NodoId(Nivel::Banca, $banca->id),
            $masterId,
            true,
            new CadenaJerarquica([$superId, $masterId]),
        );
    }

    private function paraGrupo(Grupo $grupo): ?NodoJerarquico
    {
        $banca = $grupo->banca;
        $master = $banca?->master;
        $super = $master?->superMaster;

        if ($banca === null || $master === null || $super === null) {
            return null;
        }

        $superId = new NodoId(Nivel::SuperMaster, $super->id);
        $masterId = new NodoId(Nivel::Master, $master->id);
        $bancaId = new NodoId(Nivel::Banca, $banca->id);

        return new NodoJerarquico(
            new NodoId(Nivel::Grupo, $grupo->id),
            $bancaId,
            true,
            new CadenaJerarquica([$superId, $masterId, $bancaId]),
        );
    }

    private function paraAgencia(Agencia $agencia): ?NodoJerarquico
    {
        $grupo = $agencia->grupo;
        $banca = $grupo?->banca;
        $master = $banca?->master;
        $super = $master?->superMaster;

        if ($grupo === null || $banca === null || $master === null || $super === null) {
            return null;
        }

        $superId = new NodoId(Nivel::SuperMaster, $super->id);
        $masterId = new NodoId(Nivel::Master, $master->id);
        $bancaId = new NodoId(Nivel::Banca, $banca->id);
        $grupoId = new NodoId(Nivel::Grupo, $grupo->id);

        return new NodoJerarquico(
            new NodoId(Nivel::Agencia, $agencia->id),
            $grupoId,
            true,
            new CadenaJerarquica([$superId, $masterId, $bancaId, $grupoId]),
        );
    }

    private function paraTaquilla(Taquilla $taquilla): ?NodoJerarquico
    {
        $agencia = $taquilla->agencia;
        $grupo = $agencia?->grupo;
        $banca = $grupo?->banca;
        $master = $banca?->master;
        $super = $master?->superMaster;

        if ($agencia === null || $grupo === null || $banca === null || $master === null || $super === null) {
            return null;
        }

        $superId = new NodoId(Nivel::SuperMaster, $super->id);
        $masterId = new NodoId(Nivel::Master, $master->id);
        $bancaId = new NodoId(Nivel::Banca, $banca->id);
        $grupoId = new NodoId(Nivel::Grupo, $grupo->id);
        $agenciaId = new NodoId(Nivel::Agencia, $agencia->id);

        return new NodoJerarquico(
            new NodoId(Nivel::Taquilla, $taquilla->id),
            $agenciaId,
            true,
            new CadenaJerarquica([$superId, $masterId, $bancaId, $grupoId, $agenciaId]),
        );
    }
}
