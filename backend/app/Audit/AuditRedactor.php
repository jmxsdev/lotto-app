<?php

namespace App\Audit;

use Lotto\Kernel\Auditoria\Domain\RedactorDatosSensibles;

/**
 * Adaptador de la app sobre el redactor del dominio.
 *
 * El dominio puro no lee configuración: las claves PII adicionales y el tope
 * del texto de motivo entran por construcción, y acá se inyectan desde
 * `config/audit.php`.
 */
final class AuditRedactor extends RedactorDatosSensibles
{
    public const REDACTED = self::REDACTADO;

    public const MASK = self::REDACTADO;

    public const MAX_DEPTH = self::PROFUNDIDAD_MAXIMA;

    public const MAX_KEYS = self::CLAVES_MAXIMAS;

    public const MAX_STRING = self::CADENA_MAXIMA;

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

    public function maskEmail(?string $email): ?string
    {
        return $this->enmascararCorreo($email);
    }

    public function maskMac(?string $mac): ?string
    {
        return $this->enmascararMac($mac);
    }

    public function hashFingerprint(?string $value): ?string
    {
        return $this->hashearHuella($value);
    }

    public function redactReason(?string $text): ?string
    {
        return $this->redactarMotivo($text);
    }
}
