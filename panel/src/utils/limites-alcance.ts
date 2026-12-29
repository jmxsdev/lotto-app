/**
 * Reglas de alcance del panel de límites.
 *
 * Todo lo que decide la página de límites vive acá, sin DOM ni red, para que
 * se pueda probar de forma determinista:
 *
 * - qué roles ven el panel y qué roles escriben sobre cada tipo de entidad
 *   (espejo de la política de gestión de la API, que es la autoridad);
 * - qué niveles admiten guardado masivo (la API lee y escribe de forma masiva
 *   los cinco niveles: masters, bancas, grupos, agencias y taquillas);
 * - en qué nivel arranca el panel según el rol que entra;
 * - cómo se resume una matriz de alcance (varias entidades) en una matriz
 *   juego × moneda con celdas mixtas;
 * - la forma exacta de los cuerpos de guardado masivo y por entidad;
 * - las condiciones que rodean a un guardado masivo: impacto declarado,
 *   celdas mixtas que se van a sobrescribir y motivo de auditoría obligatorio.
 */

export type TipoEntidadLimites = 'master' | 'banca' | 'grupo' | 'agencia' | 'taquilla';
export type NivelAlcance = 'masters' | 'bancas' | 'grupos' | 'agencias' | 'taquillas';

export interface FilaLimite {
  id?: number;
  limite_minimo: number | null;
  limite_maximo: number | null;
  limite_tiempo: number | null;
}

export interface EntidadAlcance {
  id: number;
  name: string;
  tipo: string;
}

export interface MatrizDeAlcance {
  juegos: { id: number }[];
  entidades: EntidadAlcance[];
  limites: Record<string, FilaLimite | null>;
}

export interface MatrizAgregada {
  limites: Record<string, FilaLimite | null>;
  mixto: Record<string, boolean>;
}

/** Roles con acceso a los límites. `super_master` y `system_admin` entran por bypass. */
const ROLES_CON_ACCESO = new Set(['super_master', 'system_admin', 'master', 'banca', 'grupo', 'agencia']);

/**
 * Roles que pueden escribir límites sobre cada tipo de entidad, según la
 * política de gestión de la jerarquía: cada rol escribe dentro de su subárbol
 * (la banca solo su banca, el grupo solo su grupo, la agencia solo su agencia
 * y sus taquillas) y los ancestros administrativos escriben hacia abajo. El
 * nivel master solo lo escriben el super_master, el propio master y el
 * principal de sistema.
 */
const ESCRITORES_POR_TIPO: Record<TipoEntidadLimites, Set<string>> = {
  master: new Set(['super_master', 'system_admin', 'master']),
  banca: new Set(['super_master', 'system_admin', 'master', 'banca']),
  grupo: new Set(['super_master', 'system_admin', 'master', 'banca', 'grupo']),
  agencia: new Set(['super_master', 'system_admin', 'master', 'banca', 'grupo', 'agencia']),
  taquilla: new Set(['super_master', 'system_admin', 'master', 'banca', 'grupo', 'agencia']),
};

/** Niveles masivos en orden de jerarquía, de la raíz hacia las hojas. */
const NIVELES_MASIVOS: NivelAlcance[] = ['masters', 'bancas', 'grupos', 'agencias', 'taquillas'];

const TIPO_POR_NIVEL: Record<NivelAlcance, TipoEntidadLimites> = {
  masters: 'master',
  bancas: 'banca',
  grupos: 'grupo',
  taquillas: 'taquilla',
  agencias: 'agencia',
};

/**
 * Primer hijo del nivel de cada rol: el panel arranca mostrando el alcance
 * masivo que el rol administra hacia abajo.
 */
const NIVEL_INICIAL_POR_ROL: Record<string, NivelAlcance> = {
  super_master: 'masters',
  master: 'bancas',
  banca: 'grupos',
  grupo: 'agencias',
  agencia: 'taquillas',
};

/**
 * Nivel de arranque sin hijo propio: el principal de sistema (y cualquier rol
 * fuera del contrato) entra por bancas.
 */
const NIVEL_INICIAL_SIN_HIJO: NivelAlcance = 'bancas';

const MONEDAS = ['bs', 'usd'] as const;

const ETIQUETA_POR_NIVEL: Record<string, string> = {
  super_master: 'Super Master',
  master: 'Master',
  banca: 'Banca',
  grupo: 'Grupo',
  agencia: 'Agencia',
  taquilla: 'Taquilla',
};

/**
 * Rótulo de la opción que abarca el nivel entero (guardado masivo).
 *
 * El artículo concuerda con el género del sustantivo: `masters` y `grupos`
 * son masculino; `bancas`, `agencias` y `taquillas`, femenino.
 */
const ROTULO_MASIVO_POR_NIVEL: Record<NivelAlcance, string> = {
  masters: 'Todos los masters',
  bancas: 'Todas las bancas',
  grupos: 'Todos los grupos',
  agencias: 'Todas las agencias',
  taquillas: 'Todas las taquillas',
};

/** Rótulo masivo de un nivel fuera del catálogo: neutro, sin inventar género. */
const ROTULO_MASIVO_SIN_NIVEL = 'Todas las entidades';

/**
 * Claves que identifican una entidad dentro de un ítem de límite. El guardado
 * masivo las quita todas: la API rechaza el alcance con entidad en los ítems
 * y un tipo de juego con esquema no acepta claves de entidad sueltas.
 */
const CLAVES_DE_ENTIDAD = ['entidad_tipo', 'entidad_id', 'banca_id', 'grupo_id', 'agencia_id', 'taquilla_id'];

/** Tipo de entidad sobre el que actúa un nivel de alcance. */
export function tipoDeNivel(nivel: NivelAlcance): TipoEntidadLimites {
  return TIPO_POR_NIVEL[nivel];
}

/** Nombre visible del nivel del que se hereda un límite. */
export function etiquetaDeNivel(nivel: string | null | undefined): string {
  if (typeof nivel !== 'string') return 'nivel superior';
  return ETIQUETA_POR_NIVEL[nivel] ?? 'nivel superior';
}

/**
 * Rótulo de la opción que abarca todas las entidades de un nivel.
 *
 * La opción del guardado masivo no puede componerse con un artículo fijo:
 * `masters` y `grupos` son masculino, `bancas`, `agencias` y `taquillas`
 * femenino. Un nivel fuera del catálogo cae a un rótulo neutro.
 */
export function rotuloMasivoDeNivel(nivel: string | null | undefined): string {
  if (typeof nivel !== 'string') return ROTULO_MASIVO_SIN_NIVEL;
  return ROTULO_MASIVO_POR_NIVEL[nivel as NivelAlcance] ?? ROTULO_MASIVO_SIN_NIVEL;
}

/** Niveles que la API permite leer y guardar de forma masiva. */
export function nivelesConGuardadoMasivo(): NivelAlcance[] {
  return [...NIVELES_MASIVOS];
}

/**
 * Nivel en el que arranca el panel de límites.
 *
 * El rol que entra ve primero el alcance masivo del primer hijo de su nivel
 * (super_master → masters, master → bancas, banca → grupos, grupo → agencias,
 * agencia → taquillas); el principal de sistema, que no tiene hijo, arranca en
 * bancas. Un `?scope=` válido de la URL tiene prioridad sobre ese default.
 */
export function nivelInicialDeLimites(
  rol: string | null | undefined,
  scopeDeUrl?: string | null,
): NivelAlcance {
  if (typeof scopeDeUrl === 'string' && NIVELES_MASIVOS.includes(scopeDeUrl as NivelAlcance)) {
    return scopeDeUrl as NivelAlcance;
  }

  if (typeof rol !== 'string') return NIVEL_INICIAL_SIN_HIJO;

  return NIVEL_INICIAL_POR_ROL[rol] ?? NIVEL_INICIAL_SIN_HIJO;
}

/** ¿El rol puede ver la configuración de límites? */
export function puedeVerLimites(rol: string | null | undefined): boolean {
  return typeof rol === 'string' && ROLES_CON_ACCESO.has(rol);
}

/**
 * ¿El rol puede escribir límites sobre entidades de ese tipo?
 *
 * El guardado masivo expande el alcance a entidades de un mismo tipo y la API
 * autoriza cada una, así que la regla es la misma en modo masivo y por entidad.
 */
export function puedeEscribirLimites(rol: string | null | undefined, tipo: TipoEntidadLimites): boolean {
  if (typeof rol !== 'string') return false;
  return ESCRITORES_POR_TIPO[tipo]?.has(rol) ?? false;
}

function mismaFila(a: FilaLimite, b: FilaLimite): boolean {
  return (
    a.limite_minimo === b.limite_minimo
    && a.limite_maximo === b.limite_maximo
    && a.limite_tiempo === b.limite_tiempo
  );
}

function sinIdentificador(fila: FilaLimite): FilaLimite {
  return {
    limite_minimo: fila.limite_minimo,
    limite_maximo: fila.limite_maximo,
    limite_tiempo: fila.limite_tiempo,
  };
}

/**
 * Resume la matriz de un alcance (una fila por entidad) en una matriz
 * juego × moneda.
 *
 * Una celda muestra valor solo cuando todas las entidades del alcance
 * coinciden; si difieren en presencia de fila o en valor, la celda queda
 * marcada como mixta y sin valor, porque el guardado masivo la aplicaría a
 * todas las entidades por igual.
 */
export function agregarMatrizDeAlcance(datos: MatrizDeAlcance): MatrizAgregada {
  const limites: Record<string, FilaLimite | null> = {};
  const mixto: Record<string, boolean> = {};

  for (const juego of datos.juegos) {
    for (const moneda of MONEDAS) {
      const clave = `${juego.id}:${moneda}`;
      const filas = datos.entidades.map((entidad) => datos.limites[`${entidad.id}:${juego.id}:${moneda}`] ?? null);
      const presentes = filas.filter((fila): fila is FilaLimite => fila !== null);

      if (presentes.length === 0) {
        limites[clave] = null;
        mixto[clave] = false;
        continue;
      }

      const todasPresentes = presentes.length === filas.length;
      const valorComun = todasPresentes && presentes.every((fila) => mismaFila(fila, presentes[0]));

      limites[clave] = valorComun ? sinIdentificador(presentes[0]) : null;
      mixto[clave] = !valorComun;
    }
  }

  return { limites, mixto };
}

function sinClavesDeEntidad(item: Record<string, unknown>): Record<string, unknown> {
  const limpio: Record<string, unknown> = {};
  for (const [clave, valor] of Object.entries(item)) {
    if (CLAVES_DE_ENTIDAD.includes(clave)) continue;
    limpio[clave] = valor;
  }
  return limpio;
}

/**
 * Cuerpo del guardado masivo: el alcance viaja en `scope` y los ítems nunca
 * llevan la entidad, porque la API rechaza esa combinación.
 */
export function construirCuerpoMasivo(
  nivel: NivelAlcance,
  items: Record<string, unknown>[],
): { scope: { tipo: NivelAlcance }; limites: Record<string, unknown>[] } {
  return {
    scope: { tipo: nivel },
    limites: items.map(sinClavesDeEntidad),
  };
}

/**
 * Cuerpo del guardado de una sola entidad: cada ítem apunta a esa entidad.
 * No se usa `scope` porque el alcance singular se expande a los descendientes.
 */
export function construirCuerpoDeEntidad(
  tipo: TipoEntidadLimites,
  id: number,
  items: Record<string, unknown>[],
): { limites: Record<string, unknown>[] } {
  return {
    limites: items.map((item) => ({ ...sinClavesDeEntidad(item), entidad_tipo: tipo, entidad_id: id })),
  };
}

export interface ImpactoDeGuardado {
  /** Entidades del alcance a las que se les aplica cada celda. */
  entidades: number;
  /** Celdas (juego × moneda) modificadas. */
  celdas: number;
}

/** Impacto de un guardado masivo, para confirmarlo antes de escribir. */
export function impactoDeGuardadoMasivo(
  entidades: number,
  items: Record<string, unknown>[],
): ImpactoDeGuardado {
  return {
    entidades: Number.isFinite(entidades) && entidades > 0 ? Math.trunc(entidades) : 0,
    celdas: items.length,
  };
}

/**
 * Celdas mixtas que el operador está por sobrescribir: juego × moneda donde
 * las entidades del alcance no coinciden, así que el valor tipeado pisa
 * valores distintos entre ellas.
 */
export function celdasMixtasTocadas(
  items: Record<string, unknown>[],
  mixto: Record<string, boolean>,
): string[] {
  const claves: string[] = [];

  for (const item of items) {
    const clave = `${item.juego_id}:${item.moneda}`;

    if (mixto[clave] === true && !claves.includes(clave)) {
      claves.push(clave);
    }
  }

  return claves;
}

/** ¿El motivo capturado alcanza para respaldar una mutación auditada? */
export function motivoCompleto(
  motivo: { reason_code?: string | null; reason_text?: string | null } | null | undefined,
): boolean {
  return typeof motivo?.reason_code === 'string' && motivo.reason_code.trim() !== '';
}
