<?php

namespace Lotto\Kernel\Configuracion\Domain;

/**
 * Parámetros configurables por entidad.
 *
 * La participación de ganancias (D-13) no vive acá: es un árbol de reparto,
 * no un parámetro de configuración.
 */
enum ParametroConfiguracion: string
{
    case MonedasPermitidas = 'monedas_permitidas';
    case VigenciaPremios = 'vigencia_premios';
    case TiempoEliminacion = 'tiempo_eliminacion';
    case MaxVentasTotales = 'max_ventas_totales';
    case LimiteMinimo = 'limite_minimo';
    case LimiteMaximo = 'limite_maximo';
    case LimiteTiempo = 'limite_tiempo';
}
