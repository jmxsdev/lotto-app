<?php

namespace Lotto\Kernel\Auditoria\Domain;

/**
 * Conjunto cerrado de códigos de motivo aceptados para acciones auditadas.
 *
 * `unspecified` y `other` son escapes explícitos para que ningún llamante
 * persista un código libre. Los códigos obsoletos se conservan, nunca se
 * quitan.
 */
enum CodigoMotivo: string
{
    case CuentaDuplicada = 'duplicate_account';
    case BajaEmpleado = 'employee_offboarding';
    case SospechaFraude = 'fraud_suspicion';
    case CorreccionDatos = 'data_correction';
    case DecisionNegocio = 'business_decision';
    case IncidenteSeguridad = 'security_incident';
    case ErrorOperativo = 'operational_error';
    case NoEspecificado = 'unspecified';
    case Otro = 'other';
}
