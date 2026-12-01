/**
 * Composición de las líneas del ticket impreso (módulo puro, sin DOM ni I/O;
 * Lin-testable vía scripts/check-pure.mjs con Node 24 type-stripping).
 *
 * Formato multi-juego (pedido 2026-09): el ticket identifica cada jugada con
 * su juego (agrupación en la plantilla Electron) y compone el texto de la
 * jugada por familia para que el jugador interprete el resultado sin
 * ambigüedad:
 *   - animalitos: "Perro #14" (animal + número).
 *   - tripletas: modalidad + número + signo + slot posicional
 *     ("Terminal #05 Triple A", "Triple C #157 Sagitario").
 *   - multi-selección (Cruzado / Par A+B): modalidad + ambos números
 *     ("Par A+B #045 + #123").
 */

export type TipoLineaTicket = 'animalitos' | 'tripletas';

/**
 * Código de modalidad backend → texto visible en el ticket. Los labels deben
 * coincidir con `DEFS` de `modalidades.ts` (misma forma de UI/payload): las
 * reimpresiones y comprobantes usan este mapa para no perder "Terminal",
 * "Punta", "Una", etc. (antes solo mapeaba triple_a/b/c).
 */
export const MODALIDADES_TRIPLETA: Readonly<Record<string, string>> = {
  triple_a: 'Triple A',
  triple_b: 'Triple B',
  triple_c: 'Triple C',
  punta: 'Punta',
  terminal: 'Terminal',
  uña: 'Una',
  una: 'Una',
  aproximacion: 'Aproximación',
  signo_terminal: 'Signo + terminal',
  signo_uña: 'Signo + una',
  signo_solo: 'Signo solo',
  arrimao: 'Arrimao',
  pegadito: 'Pegadito',
  triple_a_b: 'Par A+B',
  cruzado: 'Cruzado',
};

/** Label de la modalidad de tripleta ('triple_b' → 'Triple B'); null si no es una conocida. */
export function labelModalidad(codigo: string | null | undefined): string | null {
  if (!codigo) return null;
  return MODALIDADES_TRIPLETA[codigo] ?? null;
}

/** Siglas zodiacales → label visible; un label ya visible se devuelve igual. */
const SIGNOS: Readonly<Record<string, string>> = {
  ARI: 'Aries',
  TAU: 'Tauro',
  GEM: 'Géminis',
  CAN: 'Cáncer',
  LEO: 'Leo',
  VIR: 'Virgo',
  LIB: 'Libra',
  ESC: 'Escorpio',
  SAG: 'Sagitario',
  CAP: 'Capricornio',
  ACU: 'Acuario',
  PIS: 'Piscis',
};

/** 'GEM' → 'Géminis'; un label ya visible se conserva; vacío → ''. */
export function labelSigno(signo?: string | null): string {
  const raw = String(signo ?? '').trim();
  if (!raw) return '';
  return SIGNOS[raw.toUpperCase()] ?? raw;
}

/**
 * Comodines de animalitos con label visible en el catálogo. El backend los
 * persiste por `value` (`comodin-a`/`comodin-b`); el ticket inicial muestra el
 * label, así que historial/comprobante/detalle deben mapearlos igual.
 */
const COMODINES: Readonly<Record<string, string>> = {
  'comodin-a': 'Leoncito (comodín A)',
  'comodin-b': 'Selva Plus (comodín B)',
};

/** `comodin-a` → 'Leoncito (comodín A)'; un label se conserva; vacío → ''. */
export function labelAnimal(animal?: string | null): string {
  const raw = String(animal ?? '').trim();
  if (!raw) return '';
  return COMODINES[raw.toLowerCase()] ?? raw;
}

/** 'a' → 'Triple A'; '' si no es un slot válido. */
export function labelTriple(triple?: string | null): string {
  const slot = String(triple ?? '').trim().toLowerCase();
  return slot === 'a' || slot === 'b' || slot === 'c'
    ? `Triple ${slot.toUpperCase()}`
    : '';
}

/**
 * Slot posicional de una combinación. Solo `punta`/`terminal`/`uña` lo llevan;
 * `signo_terminal`/`signo_uña` NO (liquidan contra `triple_c` sin elegir slot)
 * y `triple_c` tampoco (evita duplicar "Triple C").
 */
export function triplePosicional(
  combinacion: Record<string, unknown> | null | undefined,
): string | null {
  const tipo = String(combinacion?.tipo ?? '');
  if (!['punta', 'terminal', 'uña', 'una'].includes(tipo)) return null;
  const slot = String(combinacion?.triple ?? '').trim().toLowerCase();
  return slot === 'a' || slot === 'b' || slot === 'c' ? slot : null;
}

/**
 * ¿La combinación es una tripleta de animalitos (WIP multi-sorteo, issue #63)?
 * Contrato §2.2: `{ modalidad: 'tripleta', selecciones: [{ animal } × 3] }`.
 */
export function esTripletaAnimalitos(
  combinacion: Record<string, unknown> | null | undefined
): boolean {
  return (
    combinacion?.modalidad === 'tripleta' &&
    Array.isArray(combinacion.selecciones) &&
    combinacion.selecciones.length === 3
  );
}

/**
 * Texto visible de una tripleta de animalitos: "Tripleta (A, B, C)".
 * null si la combinación no es una tripleta válida de 3 animales.
 */
export function textoTripletaAnimalitos(
  combinacion: Record<string, unknown> | null | undefined
): string | null {
  if (!esTripletaAnimalitos(combinacion)) return null;
  const selecciones = combinacion!.selecciones as Array<{ animal?: unknown }>;
  const animales = selecciones
    .map((s) => String(s?.animal ?? '').trim())
    .filter(Boolean);
  return animales.length === 3 ? `Tripleta (${animales.join(', ')})` : null;
}

/** Datos mínimos de una jugada para componer su texto de ticket. */
export interface LineaJugada {
  tipo: string;
  animal?: string | null;
  numero?: string | number | null;
  modalidad?: string | null;
  signo?: string | null;
  /**
   * WU-2/D3: slot posicional vendido (`a`/`b`/`c`) en `terminal`/`punta`/
   * `uña`. Se imprime como "Triple A/B/C" para que el ticket sea auditable.
   */
  triple?: string | null;
  /**
   * Multi-selección same-draw (Cruzado / Par A+B): `[{numero}, {numero}]`.
   * Se imprime como "#045 + #123" en lugar del número único.
   */
  selecciones?: ReadonlyArray<{ numero?: string | number | null }> | null;
}

/** Texto de la jugada tal como se imprime en el ticket. */
export function formatearJugada(linea: LineaJugada): string {
  const numero =
    linea.numero !== null && linea.numero !== undefined && String(linea.numero).trim() !== ''
      ? '#' + linea.numero
      : '';
  // Multi-selección same-draw (Cruzado / Par A+B): ambos números en orden.
  const selecciones = Array.isArray(linea.selecciones)
    ? linea.selecciones
        .map((s) => {
          const n = s?.numero;
          return n !== null && n !== undefined && String(n).trim() !== '' ? '#' + n : '';
        })
        .filter(Boolean)
        .join(' + ')
    : '';
  const numeros = selecciones || numero;
  if (linea.tipo === 'animalitos') {
    // Tripleta de animalitos (WIP multi-sorteo): la modalidad ya trae el
    // texto "Tripleta (A, B, C)"; el animal simple sigue mostrando "Animal #N°".
    // Los comodines Selva se persisten por value y se muestran por label.
    return [linea.modalidad, labelAnimal(linea.animal), numero].filter(Boolean).join(' ') || '-';
  }
  // Tripletas (zodiacal y numérica): la modalidad es obligatoria para
  // interpretar el resultado; el signo solo existe en las zodiacales y el
  // triple (A/B/C) solo en las posicionales. La modalidad terminal cae aquí y
  // conserva el payload legacy `{numero}` → "#05".
  const triple = labelTriple(linea.triple);
  const signo = labelSigno(linea.signo);
  return [linea.modalidad, numeros, signo, triple].filter(Boolean).join(' ') || '-';
}

/**
 * Texto de una combinación persistida para superficies de detalle
 * (Historial/Ganadores): misma composición que el ticket impreso, incluida la
 * multi-selección, el slot posicional y el label del signo.
 */
export function formatearCombinacion(
  combinacion: Record<string, unknown> | null | undefined,
): string {
  const c = combinacion ?? {};
  const tripletaAnimalitos = textoTripletaAnimalitos(c);
  const esMultiNumerica = Boolean(c.modalidad && Array.isArray(c.selecciones) && !tripletaAnimalitos);
  const esTripleta = Boolean(c.tipo) || esMultiNumerica;

  if (esTripleta) {
    return formatearJugada({
      tipo: 'tripletas',
      modalidad: labelModalidad((c.tipo ?? c.modalidad) as string | null | undefined),
      numero: esMultiNumerica ? null : ((c.numero as string | number | null) ?? null),
      signo: c.signo ? String(c.signo) : null,
      triple: triplePosicional(c),
      selecciones: esMultiNumerica
        ? (c.selecciones as ReadonlyArray<{ numero?: string | number | null }>)
        : undefined,
    });
  }

  if (tripletaAnimalitos) {
    return formatearJugada({ tipo: 'animalitos', modalidad: tripletaAnimalitos });
  }

  return formatearJugada({
    tipo: 'animalitos',
    animal: (c.animal as string | null | undefined) ?? null,
    numero: (c.numero as string | number | null) ?? null,
  });
}

/** Nombres de juego únicos de un ticket, en orden de primera aparición. */
export function nombresJuegos(lineas: ReadonlyArray<{ game?: string | null }>): string[] {
  const nombres: string[] = [];
  for (const linea of lineas) {
    const nombre = (linea.game ?? '').trim();
    if (nombre && !nombres.includes(nombre)) nombres.push(nombre);
  }
  return nombres;
}
