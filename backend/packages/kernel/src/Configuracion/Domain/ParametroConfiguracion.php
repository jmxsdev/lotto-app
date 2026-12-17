<?php

namespace Lotto\Kernel\Configuracion\Domain;

/**
 * Parámetros configurables por entidad.
 *
 * Los límites por juego (mínimo, máximo y tiempo) no viven acá: se
 * configuran en la tabla especializada del sistema de apuestas.
 *
 * La participación de ganancias (D-13) no vive acá: es un árbol de reparto,
 * no un parámetro de configuración.
 */
enum ParametroConfiguracion: string
{
    case MonedasPermitidas = 'monedas_permitidas';
    case VigenciaPremios = 'vigencia_premios';
    case TiempoEliminacion = 'tiempo_eliminacion';
}
