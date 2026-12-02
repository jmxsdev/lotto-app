/**
 * Lógica pura de horarios multi-sorteo (PR3a: REQ-MH-01..04, REQ-TF-01,
 * REQ-KB-05, REQ-KB-10; A3, A4). Sin DOM ni I/O; Lin-testable vía
 * scripts/check-pure.mjs (Node 24 type-stripping: solo sintaxis TS borrable).
 *
 * Contenido (crece por slice):
 *   - alternarHorario (toggle multiselect, KB-05), marcarTodosVisibles
 *     (Ctrl+A / `*`), expandirLineas (N horarios ⇒ N apuestas, D2).
 *   - ahoraHHMM, horarioExpirado, filtrarHorariosFuturos,
 *     seleccionadosExpirados (filtro dinámico + bloqueo al expirar, A4).
 *   - sorteosFuturos, tripletaDisponible, sorteosValidos,
 *     rangoSorteosValidos, textoSorteosValidos (tripleta de día: qué sorteos
 *     quedan y cómo se muestra el rango "desde el siguiente hasta el último").
 *   - agruparPorGroupId (resumen agrupado, MH-03).
 *   - indiceSeleccionTrasEliminar (F6: fila a seleccionar tras borrar un
 *     grupo del resumen, KB-07).
 *
 * Los horarios del catálogo bundled son cadenas "HH:MM" de 24 h con cero a la
 * izquierda; la comparación lexicográfica es equivalente a la temporal.
 */

/** Zona horaria del sorteo (A4): reloj del cliente = backend (config/app.php). */
export const ZONA_HORARIA = 'America/Caracas';

/** HH:MM actual en la zona del sorteo (America/Caracas, A4). */
export function ahoraHHMM(ahora: Date = new Date()): string {
  return new Intl.DateTimeFormat('en-GB', {
    timeZone: ZONA_HORARIA,
    hour: '2-digit',
    minute: '2-digit',
    hour12: false,
  }).format(ahora);
}

/** ¿El horario HH:MM ya pasó en la zona del sorteo? (A4: bloquea añadir). */
export function horarioExpirado(hora: string, ahora: Date = new Date()): boolean {
  return hora <= ahoraHHMM(ahora);
}

/** Solo horarios futuros del día: HH:MM > ahora (REQ-MH-04, A4). */
export function filtrarHorariosFuturos(horarios: readonly string[], ahora: Date = new Date()): string[] {
  return sorteosValidos(horarios, ahora);
}

/** Seleccionados que ya expiraron (A4: rojo, bloquean añadir, desmarcables). */
export function seleccionadosExpirados(seleccion: readonly string[], ahora: Date = new Date()): string[] {
  const ahoraStr = ahoraHHMM(ahora);
  return seleccion.filter((h) => h <= ahoraStr);
}

/**
 * Sorteos futuros del día a partir de `ahora` (HH:MM del catálogo > ahora).
 * El backend exige al menos 3 para vender una tripleta (jugada de día): se
 * liquida contra 3 sorteos distintos del mismo día.
 */
export function sorteosFuturos(horarios: readonly string[], ahora: Date = new Date()): number {
  return sorteosValidos(horarios, ahora).length;
}

/**
 * ¿Se puede vender tripleta? `ApuestaService::createApuesta` rechaza la
 * jugada cuando quedan menos de 3 sorteos futuros del día. Sin esta guarda la
 * UI ofrece la modalidad y el POST termina en 422:
 * "La tripleta requiere al menos 3 sorteos futuros del día.".
 */
export function tripletaDisponible(
  horarios: readonly string[],
  ahora: Date = new Date(),
  minimo = 3,
): boolean {
  return sorteosFuturos(horarios, ahora) >= minimo;
}

/** Sorteos estrictamente futuros (excluye el sorteo de la hora actual). */
export function sorteosValidos(horarios: readonly string[], ahora: Date = new Date()): string[] {
  const ahoraStr = ahoraHHMM(ahora);
  return horarios.filter((h) => h > ahoraStr);
}

export interface RangoSorteos {
  /** Primer sorteo válido (el siguiente al momento de la venta). */
  desde: string;
  /** Último sorteo del día. */
  hasta: string;
}

/**
 * Rango visible de la tripleta: desde el siguiente sorteo válido hasta el
 * último del día. `null` si ya no queda ninguno. Se usa en el ticket de venta
 * ("Sorteos: desde 13:00 hasta 21:00") y en el resumen.
 */
export function rangoSorteosValidos(
  horarios: readonly string[],
  ahora: Date = new Date(),
): RangoSorteos | null {
  const sorteos = sorteosValidos(horarios, ahora);
  if (sorteos.length === 0) return null;
  return { desde: sorteos[0], hasta: sorteos[sorteos.length - 1] };
}

/** Texto del rango: "13:00" si es uno solo, "desde 13:00 hasta 21:00" si no. */
export function textoSorteosValidos(horarios: readonly string[], ahora: Date = new Date()): string {
  const rango = rangoSorteosValidos(horarios, ahora);
  if (!rango) return '';
  return rango.desde === rango.hasta ? rango.desde : `desde ${rango.desde} hasta ${rango.hasta}`;
}

/** Alterna (toggle) un horario en la selección multiselect (KB-05, A3). */
export function alternarHorario(seleccion: readonly string[], hora: string): string[] {
  return seleccion.includes(hora)
    ? seleccion.filter((h) => h !== hora)
    : [...seleccion, hora];
}

/** Marca TODOS los horarios visibles (KB-05: Ctrl+A / `*` fuera de input). */
export function marcarTodosVisibles(visibles: readonly string[]): string[] {
  return [...visibles];
}

/** Base de una línea de apuesta antes de expandir por horarios (A3). */
export interface LineaBase {
  juegoId: number;
  /** Identidad estable del juego: el backend resuelve por slug, no por id. */
  juegoSlug: string;
  juegoName: string;
  juegoType: string;
  numero: string;
  animal: string | null;
  monto: number;
  moneda: 'bs' | 'usd';
  tripleModalidad: string | null;
  tripleModalidadLabel: string | null;
}

/** Línea expandida: base + horario propio + groupId del grupo (D2). */
export interface LineaExpandida extends LineaBase {
  groupId: string;
  horario: string;
}

/**
 * Identidad del juego para el POST de venta: `juego_id` es el contrato legacy
 * y `juego_slug` la identidad estable. Sin slug, la propiedad se omite para
 * que el backend caiga a `juego_id` (líneas de versiones anteriores).
 */
export function identidadJuegoParaVenta(linea: {
  juegoId: number;
  juegoSlug?: string | null;
}): { juego_id: number; juego_slug?: string } {
  const identidad: { juego_id: number; juego_slug?: string } = { juego_id: linea.juegoId };
  const slug = typeof linea.juegoSlug === 'string' ? linea.juegoSlug.trim() : '';
  if (slug !== '') identidad.juego_slug = slug;
  return identidad;
}

/**
 * Expande N horarios en N líneas de apuesta (REQ-MH-02, REQ-TF-01, D2): cada
 * línea repite la base (monto completo) y lleva su horario y el groupId del
 * grupo que comparte la jugada.
 */
export function expandirLineas(base: LineaBase, horarios: readonly string[], groupId: string): LineaExpandida[] {
  return horarios.map((horario) => ({ ...base, horario, groupId }));
}

/**
 * Agrupa líneas por groupId preservando el orden de inserción (REQ-MH-03,
 * REQ-TF-04, A3): el resumen muestra un grupo por jugada ("Perro → 14:00,
 * 17:00") aunque el POST envíe N líneas.
 */
export function agruparPorGroupId(lineas: readonly LineaExpandida[]): Array<{ groupId: string; lines: LineaExpandida[] }> {
  const grupos: Array<{ groupId: string; lines: LineaExpandida[] }> = [];
  const indice = new Map<string, number>();
  for (const l of lineas) {
    let i = indice.get(l.groupId);
    if (i === undefined) {
      i = grupos.length;
      indice.set(l.groupId, i);
      grupos.push({ groupId: l.groupId, lines: [] });
    }
    grupos[i].lines.push(l);
  }
  return grupos;
}

/**
 * Índice de la fila a seleccionar en el resumen tras eliminar un grupo
 * (F6, REQ-KB-07): con `totalGrupos` filas ANTES del borrado y el índice de
 * la fila eliminada, devuelve la fila que ocupó su lugar (mismo índice) o la
 * última restante si se eliminó la última; null si no queda ninguna fila.
 */
export function indiceSeleccionTrasEliminar(totalGrupos: number, indiceEliminado: number): number | null {
  if (totalGrupos <= 1) return null;
  return Math.min(indiceEliminado, totalGrupos - 2);
}
/** Estado visual de la tripleta según el corte de 3 sorteos futuros. */
export interface EstadoTripletaUI {
  disponible: boolean;
  /** Leyenda de corte; null cuando la tripleta está disponible. */
  mensajeCorte: string | null;
}

/**
 * Fuente única del estado visual de la tripleta (botón deshabilitado +
 * leyenda). Se usa al renderizar la modalidad, al refrescar el timer de 15 s y
 * al decidir si la selección está completa.
 */
export function estadoTripletaUI(
  horarios: readonly string[],
  ahora: Date = new Date(),
  minimo = 3,
): EstadoTripletaUI {
  const disponible = tripletaDisponible(horarios, ahora, minimo);
  return {
    disponible,
    mensajeCorte: disponible ? null : 'La tripleta está cerrada: no quedan 3 sorteos futuros del día.',
  };
}
