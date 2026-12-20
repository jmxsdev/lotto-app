/**
 * Masivo por juegos: copiar la configuración de un juego a todos los juegos.
 *
 * Semántica:
 * - del juego origen solo se copian las celdas CON VALOR; una celda vacía no
 *   viaja (present-fields-only, igual que el guardado de la tabla);
 * - cada juego destino recibe únicamente los campos que su tipo declara: los
 *   que no existan se omiten y se cuentan en el resumen, porque la API
 *   rechaza con 422 un campo que el tipo del juego no admite;
 * - el juego origen también es destino: así "todos los juegos" queda literal y
 *   las ediciones pendientes del origen se persisten;
 * - un juego cuyo tipo no admite ningún campo del origen queda sin escritura y
 *   se informa, en lugar de enviar un ítem vacío que la API rechazaría.
 */

import { camposDeLimiteAdmitidos, CAMPOS_SOPORTADOS, type JuegoConEsquemaLimites } from './limites-esquema.ts';

export interface CeldaDeConfiguracion {
  moneda: string;
  campos: Record<string, unknown>;
}

export interface PlanDeMasivoPorJuegos {
  /** Ítems listos para el batch: `juego_id`, `moneda` y solo los campos admitidos. */
  items: Record<string, unknown>[];
  /** Juegos con al menos una celda a escribir. */
  juegosDestino: number[];
  /** Juegos que quedan sin escritura porque su tipo no admite ningún campo del origen. */
  juegosSinEscritura: number[];
  /** Celdas (juego × moneda) a escribir. */
  celdas: number;
  /** Campos con valor en el origen que algún destino no admite y se omiten. */
  camposOmitidos: number;
}

/** ¿El valor de una celda cuenta como cargado? El cero sí; vacío y null no. */
function tieneValor(valor: unknown): boolean {
  return valor !== '' && valor !== null && valor !== undefined;
}

function camposConValor(campos: Record<string, unknown> | null | undefined): Record<string, unknown> {
  const conValor: Record<string, unknown> = {};

  for (const [campo, valor] of Object.entries(campos ?? {})) {
    if (!CAMPOS_SOPORTADOS.includes(campo) || !tieneValor(valor)) continue;
    conValor[campo] = valor;
  }

  return conValor;
}

export function construirPlanDeMasivoPorJuegos(datos: {
  juegos: JuegoConEsquemaLimites[];
  celdasDeOrigen: CeldaDeConfiguracion[];
}): PlanDeMasivoPorJuegos {
  const celdasConValor = (datos.celdasDeOrigen ?? [])
    .map((celda) => ({ moneda: celda.moneda, campos: camposConValor(celda.campos) }))
    .filter((celda) => Object.keys(celda.campos).length > 0);

  const items: Record<string, unknown>[] = [];
  const juegosDestino: number[] = [];
  const juegosSinEscritura: number[] = [];
  let camposOmitidos = 0;

  for (const juego of datos.juegos ?? []) {
    const admitidos = new Set(camposDeLimiteAdmitidos(juego).map((campo) => campo.key));
    let escribio = false;

    for (const celda of celdasConValor) {
      const campos: Record<string, unknown> = {};

      for (const [campo, valor] of Object.entries(celda.campos)) {
        if (admitidos.has(campo)) {
          campos[campo] = valor;
        } else {
          camposOmitidos++;
        }
      }

      if (Object.keys(campos).length === 0) continue;

      items.push({ juego_id: juego.id, moneda: celda.moneda, ...campos });
      escribio = true;
    }

    if (escribio) juegosDestino.push(juego.id);
    else juegosSinEscritura.push(juego.id);
  }

  return { items, juegosDestino, juegosSinEscritura, celdas: items.length, camposOmitidos };
}
