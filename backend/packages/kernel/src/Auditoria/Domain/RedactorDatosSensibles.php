<?php

namespace Lotto\Kernel\Auditoria\Domain;

/**
 * Redacción determinista de datos sensibles y secretos en cargas de auditoría.
 *
 * La carga conserva su forma: las claves sensibles se reemplazan en la hoja y
 * el resto de claves y posiciones de lista se mantienen. La misma entrada
 * produce siempre la misma salida y aplicarla dos veces no cambia nada, así
 * que sirve tanto al escribir como al leer.
 *
 * Las claves secretas adicionales y el tope del texto de motivo entran por
 * construcción: el dominio puro no lee configuración de ninguna aplicación.
 */
class RedactorDatosSensibles
{
    public const REDACTADO = '[REDACTED]';

    public const PROFUNDIDAD_MAXIMA = 5;

    public const CLAVES_MAXIMAS = 100;

    public const CADENA_MAXIMA = 2000;

    /**
     * Claves que nunca llegan a la traza de auditoría.
     *
     * @var array<int, string>
     */
    private const CLAVES_SECRETAS_POR_DEFECTO = [
        'password',
        'password_confirmation',
        'current_password',
        'clave_actual',
        'clave_nueva',
        'clave_cierre',
        'token',
        'access_token',
        'refresh_token',
        'remember_token',
        'secret',
        'api_key',
        'authorization',
    ];

    /**
     * @var array<int, string>
     */
    private readonly array $clavesSecretas;

    private readonly int $maxTextoMotivo;

    /**
     * @param  array<int, string>  $clavesAdicionales
     */
    public function __construct(array $clavesAdicionales = [], int $maxTextoMotivo = 500)
    {
        $adicionales = array_map(
            static fn (mixed $clave): string => strtolower((string) $clave),
            $clavesAdicionales,
        );

        $this->clavesSecretas = array_values(array_unique(
            array_merge(self::CLAVES_SECRETAS_POR_DEFECTO, $adicionales),
        ));

        $this->maxTextoMotivo = max(0, $maxTextoMotivo);
    }

    /**
     * @param  array<string|int, mixed>  $carga
     * @return array<string|int, mixed>
     */
    public function redactar(array $carga): array
    {
        return $this->redactarArray($carga, 0);
    }

    public function redactarValor(mixed $valor, ?string $clave = null): mixed
    {
        return $this->redactarEntrada($valor, $clave, 0);
    }

    public function enmascararCorreo(?string $correo): ?string
    {
        if ($correo === null) {
            return null;
        }

        $correo = trim($correo);

        if ($correo === '') {
            return null;
        }

        $arroba = strrpos($correo, '@');

        if ($arroba === false) {
            return $correo;
        }

        $local = substr($correo, 0, $arroba);
        $dominio = substr($correo, $arroba + 1);

        if ($local === '' || str_contains($local, '*')) {
            return $correo;
        }

        return mb_substr($local, 0, 1).'***@'.$dominio;
    }

    public function enmascararMac(?string $mac): ?string
    {
        if ($mac === null) {
            return null;
        }

        $mac = trim($mac);

        if ($mac === '') {
            return null;
        }

        $separador = str_contains($mac, ':') ? ':' : (str_contains($mac, '-') ? '-' : null);

        if ($separador === null) {
            return $mac;
        }

        $grupos = explode($separador, $mac);

        if (in_array('**', $grupos, true)) {
            return $mac;
        }

        $visibles = count($grupos) >= 4 ? 3 : max(0, count($grupos) - 1);

        foreach ($grupos as $indice => $grupo) {
            if ($indice >= $visibles) {
                $grupos[$indice] = '**';
            }
        }

        return implode($separador, $grupos);
    }

    public function hashearHuella(?string $valor): ?string
    {
        if ($valor === null) {
            return null;
        }

        $valor = trim($valor);

        if ($valor === '') {
            return null;
        }

        if (preg_match('/^[a-f0-9]{64}$/i', $valor) === 1) {
            return strtolower($valor);
        }

        return hash('sha256', $valor);
    }

    public function redactarMotivo(?string $texto): ?string
    {
        if ($texto === null) {
            return null;
        }

        $texto = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $texto);

        if ($texto === null) {
            return null;
        }

        $texto = preg_replace('/\s+/u', ' ', $texto);

        if ($texto === null) {
            return null;
        }

        $texto = trim($texto);

        if ($texto === '') {
            return null;
        }

        $texto = preg_replace('/\bBearer\s+[A-Za-z0-9\-._~+\/]+=*/iu', 'Bearer [REDACTED]', $texto);
        $texto = $texto !== null
            ? preg_replace('/\b(password|passwd|clave|token|secret|api[_-]?key|authorization)\s*[:=]\s*\S+/iu', '$1=[REDACTED]', $texto)
            : null;
        $texto = $texto !== null
            ? preg_replace('/\b[a-f0-9]{32,}\b/iu', '[REDACTED]', $texto)
            : null;

        if ($texto === null) {
            return null;
        }

        $texto = trim($texto);

        return $texto !== '' ? mb_substr($texto, 0, $this->maxTextoMotivo) : null;
    }

    /**
     * @param  array<string|int, mixed>  $carga
     * @return array<string|int, mixed>
     */
    private function redactarArray(array $carga, int $profundidad): array
    {
        if ($profundidad >= self::PROFUNDIDAD_MAXIMA) {
            return [];
        }

        $resultado = [];
        $cantidad = 0;

        foreach ($carga as $clave => $valor) {
            if ($cantidad >= self::CLAVES_MAXIMAS) {
                break;
            }

            $resultado[$clave] = $this->redactarEntrada($valor, is_string($clave) ? $clave : null, $profundidad + 1);
            $cantidad++;
        }

        return $resultado;
    }

    private function redactarEntrada(mixed $valor, ?string $clave, int $profundidad): mixed
    {
        $normalizada = $clave !== null ? strtolower(trim($clave)) : null;

        if ($normalizada !== null && is_string($valor)) {
            if ($normalizada === 'email' || $normalizada === 'actor_email') {
                return $this->enmascararCorreo($valor) ?? $valor;
            }

            if ($normalizada === 'actor_label' && str_contains($valor, '@')) {
                return $this->enmascararCorreo($valor) ?? $valor;
            }

            if ($normalizada === 'mac_address' || $normalizada === 'mac' || $normalizada === 'device_mac') {
                return $this->enmascararMac($valor) ?? $valor;
            }

            if ($normalizada === 'device_fingerprint' || $normalizada === 'fingerprint') {
                return $this->hashearHuella($valor) ?? $valor;
            }

            if ($normalizada === 'activation_code') {
                return $this->enmascararCodigoActivacion($valor) ?? $valor;
            }

            if ($normalizada === 'reason_text') {
                return $this->redactarMotivo($valor);
            }
        }

        if ($normalizada !== null && in_array($normalizada, $this->clavesSecretas, true)) {
            return self::REDACTADO;
        }

        if (is_array($valor)) {
            return $this->redactarArray($valor, $profundidad);
        }

        return is_string($valor) ? mb_substr($valor, 0, self::CADENA_MAXIMA) : $valor;
    }

    private function enmascararCodigoActivacion(string $codigo): ?string
    {
        $codigo = trim($codigo);

        if ($codigo === '') {
            return null;
        }

        if (str_starts_with($codigo, '****')) {
            return $codigo;
        }

        if (mb_strlen($codigo) <= 4) {
            return '****';
        }

        return '****'.mb_substr($codigo, -4);
    }
}
