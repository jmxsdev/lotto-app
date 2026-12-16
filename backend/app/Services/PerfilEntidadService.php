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
    /**
     * Campos que pueden ser requeridos por tipo y su clave de error en la API.
     *
     * @var array<string, string>
     */
    private const SECCION_POR_CAMPO = [
        'email' => 'contacto.email',
        'telefono' => 'contacto.telefono',
        'direccion' => 'contacto.direccion',
        'estado' => 'contacto.estado',
        'municipio' => 'contacto.municipio',
        'rif' => 'fiscal.rif',
        'razon_social' => 'fiscal.razon_social',
        'direccion_fiscal' => 'fiscal.direccion_fiscal',
        'pais' => 'fiscal.pais',
        'regimen_fiscal' => 'fiscal.regimen_fiscal',
    ];

    public function __construct(
        private readonly ValidadorFicha $validador,
    ) {}

    private function valorCampo(PerfilEntidad $perfil, string $campo): ?string
    {
        return match ($campo) {
            'nombre' => $perfil->nombre,
            'codigo' => $perfil->codigo,
            'email' => $perfil->contacto->email,
            'telefono' => $perfil->contacto->telefono,
            'direccion' => $perfil->contacto->direccion,
            'estado' => $perfil->contacto->estado,
            'municipio' => $perfil->contacto->municipio,
            'rif' => $perfil->fiscal->rif,
            'razon_social' => $perfil->fiscal->razonSocial,
            'direccion_fiscal' => $perfil->fiscal->direccionFiscal,
            'pais' => $perfil->fiscal->pais,
            'regimen_fiscal' => $perfil->fiscal->regimenFiscal,
            default => null,
        };
    }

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

        try {
            $perfil = new PerfilEntidad(
                nombre: (string) $entidad->getAttribute('name'),
                codigo: (string) $entidad->getAttribute('code'),
                contacto: FichaContacto::desde($contacto),
                fiscal: FichaFiscal::desde($fiscal),
            );
        } catch (\InvalidArgumentException $e) {
            throw ValidationException::withMessages(['fiscal' => $e->getMessage()]);
        }

        $resultado = $this->validador->validarPerfil($perfil, $tipo);
        $errores = $resultado->errores();

        if ($errores !== []) {
            // Los requeridos por tipo llegan con el nombre del campo; la API
            // los expone bajo la sección a la que pertenecen (`fiscal.rif`).
            foreach (self::SECCION_POR_CAMPO as $campo => $claveApi) {
                if (! array_key_exists($campo, $errores)) {
                    continue;
                }

                if ($this->valorCampo($perfil, $campo) === null) {
                    $errores[$claveApi] = $errores[$campo];
                    unset($errores[$campo]);
                }
            }

            throw ValidationException::withMessages($errores);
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
