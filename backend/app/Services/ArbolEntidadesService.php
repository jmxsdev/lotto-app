<?php

namespace App\Services;

use App\Models\Agencia;
use App\Models\Banca;
use App\Models\Grupo;
use App\Models\Master;
use App\Models\SuperMaster;
use App\Models\Taquilla;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Lotto\Kernel\Identidad\Domain\Nivel;
use Lotto\Kernel\Jerarquia\Domain\EntidadRef;

/**
 * Dueño único de la navegación Eloquent del árbol de entidades.
 *
 * Resuelve padre, hijos, ancestros, descendientes y cadenas contra los
 * modelos del árbol. La regla es la del kernel: cada nivel cuelga de su
 * padre directo (taquilla → agencia → grupo → banca → master →
 * super_master); sin padre resoluble no hay navegación, nunca un salto de
 * nivel. No conoce porcentajes: eso es responsabilidad de
 * `ParticipacionService`.
 */
final class ArbolEntidadesService
{
    /** @var string[] Tipos de entidad del árbol, en orden raíz → hoja. */
    public const TIPOS = [
        Nivel::SuperMaster->value,
        Nivel::Master->value,
        Nivel::Banca->value,
        Nivel::Grupo->value,
        Nivel::Agencia->value,
        Nivel::Taquilla->value,
    ];

    public function entidad(EntidadRef $entidad): ?Model
    {
        return match ($entidad->tipo) {
            'super_master' => SuperMaster::find($entidad->id),
            'master' => Master::find($entidad->id),
            'banca' => Banca::find($entidad->id),
            'grupo' => Grupo::find($entidad->id),
            'agencia' => Agencia::find($entidad->id),
            'taquilla' => Taquilla::find($entidad->id),
            default => null,
        };
    }

    public function tipoDe(Model $modelo): ?string
    {
        return match (true) {
            $modelo instanceof SuperMaster => 'super_master',
            $modelo instanceof Master => 'master',
            $modelo instanceof Banca => 'banca',
            $modelo instanceof Grupo => 'grupo',
            $modelo instanceof Agencia => 'agencia',
            $modelo instanceof Taquilla => 'taquilla',
            default => null,
        };
    }

    public function nivelDe(Model|EntidadRef $entidad): ?Nivel
    {
        return $entidad instanceof EntidadRef
            ? $entidad->nivel()
            : Nivel::tryFrom($this->tipoDe($entidad) ?? '');
    }

    public function padreDe(EntidadRef $entidad): ?EntidadRef
    {
        $modelo = $this->entidad($entidad);

        if ($modelo === null) {
            return null;
        }

        return $this->padreDelModelo($modelo);
    }

    /**
     * Hijos directos de una entidad, como pares referencia + modelo.
     *
     * El modelo puede pasarse ya cargado para no repetir la búsqueda cuando
     * el llamador ya lo tiene.
     *
     * @return array<int, array{0: EntidadRef, 1: Model}>
     */
    public function hijosDe(EntidadRef $entidad, ?Model $modelo = null): array
    {
        $modelo ??= $this->entidad($entidad);

        if ($modelo === null) {
            return [];
        }

        $hijos = match (true) {
            $modelo instanceof SuperMaster => Master::query()
                ->where('super_master_id', $modelo->id)
                ->orderBy('id')
                ->get()
                ->map(fn (Master $hijo): array => [new EntidadRef('master', (int) $hijo->id), $hijo]),
            $modelo instanceof Master => Banca::query()
                ->where('master_id', $modelo->id)
                ->orderBy('id')
                ->get()
                ->map(fn (Banca $hijo): array => [new EntidadRef('banca', (int) $hijo->id), $hijo]),
            $modelo instanceof Banca => Grupo::query()
                ->where('banca_id', $modelo->id)
                ->orderBy('id')
                ->get()
                ->map(fn (Grupo $hijo): array => [new EntidadRef('grupo', (int) $hijo->id), $hijo]),
            $modelo instanceof Grupo => Agencia::query()
                ->where('grupo_id', $modelo->id)
                ->orderBy('id')
                ->get()
                ->map(fn (Agencia $hijo): array => [new EntidadRef('agencia', (int) $hijo->id), $hijo]),
            $modelo instanceof Agencia => Taquilla::query()
                ->where('agencia_id', $modelo->id)
                ->orderBy('id')
                ->get()
                ->map(fn (Taquilla $hijo): array => [new EntidadRef('taquilla', (int) $hijo->id), $hijo]),
            default => new Collection,
        };

        return $hijos->all();
    }

    /**
     * Ancestros de una entidad, del padre directo hacia la raíz.
     *
     * @return EntidadRef[]
     */
    public function ancestros(EntidadRef $entidad): array
    {
        $ancestros = [];
        $actual = $entidad;

        while (($padre = $this->padreDe($actual)) !== null) {
            $ancestros[] = $padre;
            $actual = $padre;
        }

        return $ancestros;
    }

    /**
     * @return EntidadRef[]
     */
    public function descendientes(EntidadRef $raiz): array
    {
        $modelo = $this->entidad($raiz);

        if ($modelo === null) {
            return [];
        }

        $descendientes = [];

        foreach ($this->hijosDe($raiz, $modelo) as [$hijoRef]) {
            $descendientes[] = $hijoRef;
            $descendientes = array_merge($descendientes, $this->descendientes($hijoRef));
        }

        return $descendientes;
    }

    /**
     * Cadena de referencias raíz → entidad, ambos inclusive.
     *
     * @return EntidadRef[]
     */
    public function cadenaDeRefs(EntidadRef $entidad): array
    {
        return array_reverse(array_merge([$entidad], $this->ancestros($entidad)));
    }

    /**
     * Cadena de modelos raíz → entidad, ambos inclusive.
     *
     * @return Model[]
     */
    public function cadenaDeModelos(Model $entidad): array
    {
        $cadena = [$entidad];
        $actual = $entidad;

        while (($padre = $this->padreDelModelo($actual)) !== null) {
            $modeloPadre = $this->entidad($padre);

            if ($modeloPadre === null) {
                break;
            }

            $cadena[] = $modeloPadre;
            $actual = $modeloPadre;
        }

        return array_reverse($cadena);
    }

    private function padreDelModelo(Model $modelo): ?EntidadRef
    {
        return match (true) {
            $modelo instanceof Master => $modelo->super_master_id !== null
                ? new EntidadRef('super_master', (int) $modelo->super_master_id)
                : null,
            $modelo instanceof Banca => $modelo->master_id !== null
                ? new EntidadRef('master', (int) $modelo->master_id)
                : null,
            $modelo instanceof Grupo => $modelo->banca_id !== null
                ? new EntidadRef('banca', (int) $modelo->banca_id)
                : null,
            $modelo instanceof Agencia => $modelo->grupo_id !== null
                ? new EntidadRef('grupo', (int) $modelo->grupo_id)
                : null,
            $modelo instanceof Taquilla => $modelo->agencia_id !== null
                ? new EntidadRef('agencia', (int) $modelo->agencia_id)
                : null,
            default => null,
        };
    }
}
