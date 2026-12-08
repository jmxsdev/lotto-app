<?php

namespace App\Services;

use App\Models\Agencia;
use App\Models\Banca;
use App\Models\Grupo;
use App\Models\PerfilEntidadRegistro;
use App\Models\Taquilla;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Lotto\Kernel\Entidades\Domain\FichaContacto;
use Lotto\Kernel\Entidades\Domain\FichaFiscal;
use Lotto\Kernel\Entidades\Domain\PerfilEntidad;
use Lotto\Kernel\Entidades\Domain\ValidadorFicha;

/**
 * Adaptador Eloquent de la ficha de contacto/fiscal.
 *
 * La tabla genérica es la fuente nueva; las columnas legacy de banca, grupo,
 * agencia y taquilla se leen como fallback y se sincronizan al guardar.
 */
final class PerfilEntidadService
{
    public function __construct(
        private readonly ValidadorFicha $validador,
    ) {}

    /**
     * @return array{entidad: array{tipo: string, id: int}, perfil: array<string, mixed>}
     */
    public function obtener(string $tipo, Model $entidad): array
    {
        $registro = $this->registro($tipo, $entidad);
        $contacto = $registro?->contacto ?? $this->legacyContacto($entidad);
        $fiscal = $registro?->fiscal ?? $this->legacyFiscal($entidad);

        $perfil = new PerfilEntidad(
            nombre: (string) $entidad->getAttribute('name'),
            codigo: (string) $entidad->getAttribute('code'),
            contacto: FichaContacto::desde($contacto),
            fiscal: FichaFiscal::desde($fiscal),
        );

        return [
            'entidad' => ['tipo' => $tipo, 'id' => (int) $entidad->getKey()],
            'perfil' => $perfil->aArray(),
        ];
    }

    /**
     * @param  array{contacto?: array<string, mixed>, fiscal?: array<string, mixed>}  $datos
     * @return array{entidad: array{tipo: string, id: int}, perfil: array<string, mixed>}
     */
    public function guardar(string $tipo, Model $entidad, array $datos, User $actor): array
    {
        $contacto = $datos['contacto'] ?? [];
        $fiscal = $datos['fiscal'] ?? [];

        $perfil = new PerfilEntidad(
            nombre: (string) $entidad->getAttribute('name'),
            codigo: (string) $entidad->getAttribute('code'),
            contacto: FichaContacto::desde($contacto),
            fiscal: FichaFiscal::desde($fiscal),
        );

        $resultado = $this->validador->validarPerfil($perfil);

        if (! $resultado->esValido()) {
            throw ValidationException::withMessages($resultado->errores());
        }

        DB::transaction(function () use ($tipo, $entidad, $perfil, $actor): void {
            PerfilEntidadRegistro::updateOrCreate(
                [
                    'entidad_tipo' => $tipo,
                    'entidad_id' => (int) $entidad->getKey(),
                ],
                [
                    'contacto' => $perfil->contacto->aArray(),
                    'fiscal' => $perfil->fiscal->aArray(),
                    'created_by' => $actor->id,
                    'updated_by' => $actor->id,
                ],
            );

            $this->sincronizarLegacy($entidad, $perfil);
        });

        return $this->obtener($tipo, $entidad);
    }

    private function registro(string $tipo, Model $entidad): ?PerfilEntidadRegistro
    {
        return PerfilEntidadRegistro::query()
            ->where('entidad_tipo', $tipo)
            ->where('entidad_id', (int) $entidad->getKey())
            ->first();
    }

    /**
     * @return array<string, mixed>
     */
    private function legacyContacto(Model $entidad): array
    {
        if (! $this->tieneColumnasLegacy($entidad)) {
            return [];
        }

        return [
            'email' => $entidad->getAttribute('email'),
            'telefono' => $entidad->getAttribute('telefono'),
            'direccion' => $entidad->getAttribute('direccion'),
            'estado' => $entidad->getAttribute('estado'),
            'municipio' => $entidad->getAttribute('municipio'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function legacyFiscal(Model $entidad): array
    {
        if (! $this->tieneColumnasLegacy($entidad)) {
            return [];
        }

        return [
            'rif' => $entidad->getAttribute('rif'),
        ];
    }

    private function tieneColumnasLegacy(Model $entidad): bool
    {
        return $entidad instanceof Banca
            || $entidad instanceof Grupo
            || $entidad instanceof Agencia
            || $entidad instanceof Taquilla;
    }

    private function sincronizarLegacy(Model $entidad, PerfilEntidad $perfil): void
    {
        if (! $this->tieneColumnasLegacy($entidad)) {
            return;
        }

        $entidad->update([
            'rif' => $perfil->fiscal->rif,
            'email' => $perfil->contacto->email,
            'telefono' => $perfil->contacto->telefono,
            'direccion' => $perfil->contacto->direccion,
            'estado' => $perfil->contacto->estado,
            'municipio' => $perfil->contacto->municipio,
        ]);
    }
}
