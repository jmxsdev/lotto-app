<?php

namespace App\Models\Concerns;

use App\Models\ConfiguracionEntidad;
use App\Models\PerfilEntidadRegistro;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Expone la configuración propia y la ficha de contacto/fiscal de una entidad
 * en la respuesta plana que consume la API.
 *
 * Los datos viven en `configuraciones_entidad` y `perfiles_entidad`; los
 * accesores solo los proyectan con los nombres de campo que usa el panel.
 */
trait ExponePerfilYConfiguracionDeEntidad
{
    public function perfilEntidad(): HasOne
    {
        return $this->hasOne(PerfilEntidadRegistro::class, 'entidad_id')
            ->where('entidad_tipo', static::TIPO_ENTIDAD);
    }

    public function configuracionesEntidad(): HasMany
    {
        return $this->hasMany(ConfiguracionEntidad::class, 'entidad_id')
            ->where('entidad_tipo', static::TIPO_ENTIDAD);
    }

    public function getRifAttribute(): ?string
    {
        $fiscal = $this->perfilEntidad?->fiscal ?? [];

        return $fiscal['rif'] ?? null;
    }

    public function getEmailAttribute(): ?string
    {
        return $this->valorDeContacto('email');
    }

    public function getTelefonoAttribute(): ?string
    {
        return $this->valorDeContacto('telefono');
    }

    public function getDireccionAttribute(): ?string
    {
        return $this->valorDeContacto('direccion');
    }

    public function getEstadoAttribute(): ?string
    {
        return $this->valorDeContacto('estado');
    }

    public function getMunicipioAttribute(): ?string
    {
        return $this->valorDeContacto('municipio');
    }

    public function getMonedasPermitidasAttribute(): ?array
    {
        $valor = $this->valorDeConfiguracion('monedas_permitidas');

        return is_array($valor) ? $valor : null;
    }

    public function getVigenciaPremiosAttribute(): ?int
    {
        return $this->enteroDeConfiguracion('vigencia_premios');
    }

    public function getTiempoEliminacionAttribute(): ?int
    {
        return $this->enteroDeConfiguracion('tiempo_eliminacion');
    }

    private function valorDeContacto(string $campo): ?string
    {
        $contacto = $this->perfilEntidad?->contacto ?? [];
        $valor = $contacto[$campo] ?? null;

        return $valor === null ? null : (string) $valor;
    }

    private function valorDeConfiguracion(string $clave): mixed
    {
        return $this->configuracionesEntidad->firstWhere('clave', $clave)?->valor;
    }

    private function enteroDeConfiguracion(string $clave): ?int
    {
        $valor = $this->valorDeConfiguracion($clave);

        return $valor === null ? null : (int) $valor;
    }
}
