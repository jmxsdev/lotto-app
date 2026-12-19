<?php

namespace App\Audit;

use Lotto\Kernel\Auditoria\Domain\CatalogoAcciones;

/**
 * Catálogo de acciones auditables de la app: base del kernel + acciones
 * propias.
 *
 * Es la única fuente de metadatos (prioridad, política de motivo, tipo de
 * entidad y motivo automático) para las 76 acciones de `AuditAction`.
 */
final class CatalogoAccionesAuditoria
{
    private static ?CatalogoAcciones $instancia = null;

    public static function instancia(): CatalogoAcciones
    {
        return self::$instancia ??= CatalogoAcciones::base()
            ->con(...CatalogoAccionesPropias::entradas());
    }
}
