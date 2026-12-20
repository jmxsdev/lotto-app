/**
 * Masivo por juegos: lo que se escribe en la fila especial "Todos los juegos"
 * se aplica a todos los juegos cargados.
 *
 * Semántica:
 * - de la fila especial solo viajan las celdas CON VALOR; una celda vacía no
 *   viaja (present-fields-only, igual que el guardado de la tabla);
 * - cada juego destino recibe únicamente los campos que su tipo declara: los
 *   que no existan se omiten y se cuentan en el resumen, porque la API
 *   rechaza con 422 un campo que el tipo del juego no admite;
 * - el destino es siempre el catálogo completo de juegos cargados, sin
 *   importar el filtro ni la página que se esté mirando;
 * - un juego cuyo tipo no admite ningún campo de la fila especial queda sin
 *   escritura y se informa, en lugar de enviar un ítem vacío que la API
 *   rechazaría.
 *
 * Cuando el operador además editó celdas individuales, `fusionarItemsDeGuardado`
 * combina ambos conjuntos: la fila especial gana en los campos que trae con
 * valor y el resto de las ediciones se conserva.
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

const CLAVES_DE_CELDA = ['juego_id', 'moneda'] as const;

function camposDeItem(item: Record<string, unknown>): Record<string, unknown> {
  const campos: Record<string, unknown> = {};

  for (const [clave, valor] of Object.entries(item ?? {})) {
    if ((CLAVES_DE_CELDA as readonly string[]).includes(clave)) continue;
    campos[clave] = valor;
  }

  return campos;
}

/**
 * Ítems finales de un guardado que combina la fila especial "Todos los juegos"
 * con las celdas editadas una por una.
 *
 * La fusión es por juego y moneda: cada celda produce un solo ítem. En los
 * campos, la fila especial gana siempre que trae un valor (el cero cuenta como
 * valor) y las ediciones individuales se conservan en los campos que la fila
 * deja vacíos. El orden es determinista: primero las celdas de la fila
 * especial, después las celdas editadas que la fila no cubre.
 */
export function fusionarItemsDeGuardado(datos: {
  itemsDeTodosLosJuegos: Record<string, unknown>[];
  itemsEditados: Record<string, unknown>[];
}): Record<string, unknown>[] {
  const porCelda = new Map<string, { juego_id: unknown; moneda: unknown; campos: Record<string, unknown> }>();

  for (const item of datos.itemsDeTodosLosJuegos ?? []) {
    const clave = `${item.juego_id}:${item.moneda}`;
    const campos = camposDeItem(item);
    const existente = porCelda.get(clave);

    if (existente) {
      Object.assign(existente.campos, campos);
      continue;
    }

    porCelda.set(clave, { juego_id: item.juego_id, moneda: item.moneda, campos });
  }

  for (const item of datos.itemsEditados ?? []) {
    const clave = `${item.juego_id}:${item.moneda}`;
    const campos = camposDeItem(item);
    const existente = porCelda.get(clave);

    if (!existente) {
      porCelda.set(clave, { juego_id: item.juego_id, moneda: item.moneda, campos });
      continue;
    }

    for (const [campo, valor] of Object.entries(campos)) {
      if (campo in existente.campos) continue;
      existente.campos[campo] = valor;
    }
  }

  return [...porCelda.values()].map((celda) => ({
    juego_id: celda.juego_id,
    moneda: celda.moneda,
    ...celda.campos,
  }));
}

