<?php

namespace App\Audit;

use Lotto\Kernel\Auditoria\Domain\RedactorDatosSensibles;

/**
 * Adaptador de la app sobre el redactor del dominio.
 *
 * El dominio puro no lee configuración: las claves PII adicionales y el tope
 * del texto de motivo entran por construcción, y acá se inyectan desde
 * `config/audit.php`.
 *
 * El redactor del kernel cubre correo, MAC, huella, código de activación,
 * claves secretas y texto de motivo. Acá se agregan las dos máscaras de PII
 * que el dominio no enmascara por clave (teléfono y RIF) y se aplican sobre
 * la carga ya redactada por el kernel, para no duplicar su recorrido ni sus
 * límites de profundidad y cantidad de claves.
 */
final class AuditRedactor extends RedactorDatosSensibles
{
    public const REDACTED = self::REDACTADO;

    public const MASK = self::REDACTADO;

    public const MAX_DEPTH = self::PROFUNDIDAD_MAXIMA;

    public const MAX_KEYS = self::CLAVES_MAXIMAS;

    public const MAX_STRING = self::CADENA_MAXIMA;

    /**
     * @var array<int, string>
     */
    private const CLAVES_TELEFONO = ['telefono', 'phone', 'telefono_contacto'];

    /**
     * @var array<int, string>
     */
    private const CLAVES_RIF = ['rif', 'fiscal_rif'];

    public function __construct()
    {
        parent::__construct(
            clavesAdicionales: (array) config('audit.pii.keys', []),
            maxTextoMotivo: (int) config('audit.reasons.text_max', 500),
        );
    }

    /**
     * @param  array<string|int, mixed>  $payload
     * @return array<string|int, mixed>
     */
    public function redact(array $payload): array
    {
        return $this->redactar($payload);
    }

    public function redactValue(mixed $value, ?string $key = null): mixed
    {
        return $this->redactarValor($value, $key);
    }

    /**
     * @param  array<string|int, mixed>  $carga
     * @return array<string|int, mixed>
     */
    public function redactar(array $carga): array
    {
        return $this->enmascararPii(parent::redactar($carga));
    }

    public function redactarValor(mixed $valor, ?string $clave = null): mixed
    {
        return $this->enmascararPiiValor(parent::redactarValor($valor, $clave), $clave);
    }

    public function maskEmail(?string $email): ?string
    {
        return $this->enmascararCorreo($email);
    }

    public function maskMac(?string $mac): ?string
    {
        return $this->enmascararMac($mac);
    }

    /**
     * Mask a phone number keeping only its last 4 digits (design 5.4:
     * `***-***-1234`). Idempotent: an already masked value passes through.
     */
    public function maskPhone(?string $phone): ?string
    {
        if ($phone === null) {
            return null;
        }

        $phone = trim($phone);

        if ($phone === '') {
            return null;
        }

        if (str_contains($phone, '*')) {
            return $phone;
        }

        $digits = preg_replace('/\D+/', '', $phone) ?? '';

        if ($digits === '') {
            return $phone;
        }

        if (strlen($digits) <= 4) {
            return '***-***-****';
        }

        return '***-***-'.substr($digits, -4);
    }

    /**
     * Mask a Venezuelan RIF (`V/E/J/G` + digits) keeping only the type letter
     * and the check digit: `J-12345678-9` → `J-********-9`. Idempotent: an
     * already masked value passes through; values outside the RIF pattern are
     * left untouched (they were already rejected by the domain validator).
     */
    public function maskRif(?string $rif): ?string
    {
        if ($rif === null) {
            return null;
        }

        $rif = trim($rif);

        if ($rif === '') {
            return null;
        }

        if (str_contains($rif, '*')) {
            return $rif;
        }

        if (preg_match('/^([VEJG])\s*-?\d{8}-?\d$/i', $rif, $matches) !== 1) {
            return $rif;
        }

        return strtoupper($matches[1]).'-'.str_repeat('*', 8).'-'.substr($rif, -1);
    }

    public function hashFingerprint(?string $value): ?string
    {
        return $this->hashearHuella($value);
    }

    public function redactReason(?string $text): ?string
    {
        return $this->redactarMotivo($text);
    }

    /**
     * @param  array<string|int, mixed>  $carga
     * @return array<string|int, mixed>
     */
    private function enmascararPii(array $carga): array
    {
        foreach ($carga as $clave => $valor) {
            $carga[$clave] = $this->enmascararPiiValor($valor, is_string($clave) ? $clave : null);
        }

        return $carga;
    }

    private function enmascararPiiValor(mixed $valor, ?string $clave): mixed
    {
        if (is_array($valor)) {
            return $this->enmascararPii($valor);
        }

        if (! is_string($valor) || $clave === null) {
            return $valor;
        }

        $normalizada = strtolower(trim($clave));

        if (in_array($normalizada, self::CLAVES_TELEFONO, true)) {
            return $this->maskPhone($valor) ?? $valor;
        }

        if (in_array($normalizada, self::CLAVES_RIF, true)) {
            return $this->maskRif($valor) ?? $valor;
        }

        return $valor;
    }
}
