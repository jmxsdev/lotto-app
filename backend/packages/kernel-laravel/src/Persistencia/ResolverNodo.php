<?php

namespace Lotto\KernelLaravel\Persistencia;

use App\Models\Agencia;
use App\Models\Apuesta;
use App\Models\Banca;
use App\Models\CierreCaja;
use App\Models\Grupo;
use App\Models\JuegoLimite;
use App\Models\Master;
use App\Models\SuperMaster;
use App\Models\Taquilla;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Lotto\Kernel\Identidad\Domain\Nivel;
use Lotto\Kernel\Identidad\Domain\Rol;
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

    /**
     * Traduce una fila de negocio (apuesta, ticket, cierre o límite) al nodo
     * de su ámbito efectivo. Devuelve null si el recurso no tiene cadena.
     */
    public function paraRecurso(Model $modelo): ?NodoJerarquico
    {
        return match (true) {
            $modelo instanceof Apuesta,
            $modelo instanceof Ticket,
            $modelo instanceof CierreCaja => $modelo->taquilla !== null
                ? $this->paraEntidad($modelo->taquilla)
                : null,
            $modelo instanceof JuegoLimite => $this->paraLimite($modelo),
            default => null,
        };
    }

    private function paraLimite(JuegoLimite $limite): ?NodoJerarquico
    {
        $modelo = $limite->entidad;

        // Si la entidad del límite no tiene cadena completa (p. ej. una
        // taquilla legacy sin agencia), se cae al ancestro más cercano que sí
        // pueda representarse como nodo.
        for ($i = 0; $i < 6 && $modelo !== null; $i++) {
            $nodo = $this->paraEntidad($modelo);

            if ($nodo !== null) {
                return $nodo;
            }

            $modelo = match (true) {
                $modelo instanceof Taquilla => $modelo->agencia ?? $modelo->grupo,
                $modelo instanceof Agencia => $modelo->grupo,
                $modelo instanceof Grupo => $modelo->banca,
                $modelo instanceof Banca => $modelo->master,
                $modelo instanceof Master => $modelo->superMaster,
                default => null,
            };
        }

        return null;
    }

    /**
     * Nodo padre que corresponde a un rol y a los vínculos efectivos de un
     * alta/edición. Devuelve null cuando no se puede resolver la cadena.
     *
     * @param  array<string, mixed>  $data
     */
    public function padreParaRol(Rol $rol, array $data, ?User $target = null): ?NodoJerarquico
    {
        return match ($rol) {
            Rol::Banca => $this->padreDeBanca($this->bindingId('banca_id', $data, $target)),
            Rol::Grupo => $this->padreDeGrupo($this->bindingId('grupo_id', $data, $target)),
            Rol::Agencia => $this->padreDeAgencia($this->bindingId('agencia_id', $data, $target)),
            Rol::Taquilla => $this->padreDeTaquilla($this->bindingId('taquilla_id', $data, $target)),
            default => null,
        };
    }

    private function padreDeBanca(?int $bancaId): ?NodoJerarquico
    {
        $banca = $bancaId !== null ? Banca::find($bancaId) : null;
        $master = $banca?->master;

        return $master !== null ? $this->paraMaster($master) : null;
    }

    private function padreDeGrupo(?int $grupoId): ?NodoJerarquico
    {
        $grupo = $grupoId !== null ? Grupo::find($grupoId) : null;
        $banca = $grupo?->banca;

        return $banca !== null ? $this->paraBanca($banca) : null;
    }

    private function padreDeAgencia(?int $agenciaId): ?NodoJerarquico
    {
        $agencia = $agenciaId !== null ? Agencia::find($agenciaId) : null;
        $grupo = $agencia?->grupo;

        return $grupo !== null ? $this->paraGrupo($grupo) : null;
    }

    private function padreDeTaquilla(?int $taquillaId): ?NodoJerarquico
    {
        $taquilla = $taquillaId !== null ? Taquilla::find($taquillaId) : null;
        $agencia = $taquilla?->agencia;

        return $agencia !== null ? $this->paraAgencia($agencia) : null;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function bindingId(string $key, array $data, ?User $target): ?int
    {
        if (array_key_exists($key, $data)) {
            return $data[$key] !== null ? (int) $data[$key] : null;
        }

        if ($target !== null && $target->{$key} !== null) {
            return (int) $target->{$key};
        }

        return null;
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
