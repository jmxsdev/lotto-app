/**
 * Reglas de esquema de límites por tipo de juego.
 *
 * El `limites_schema` del tipo de juego decide qué columnas ve el panel y qué
 * claves acepta la API: `JuegoLimiteService::validarClavesEsquema()` aborta con
 * 422 si un ítem lleva un campo de límite que el tipo del juego no declara.
 * Estas reglas viven acá, sin DOM ni red, para que la tabla y el guardado
 * masivo por juegos usen exactamente la misma definición de campo admitido.
 */

export interface CampoLimiteEsquema {
  key: string;
  label: string;
  type?: string | null;
  source?: string | null;
}

export interface JuegoConEsquemaLimites {
  id: number;
  name?: string;
  tipo?: { limites_schema?: CampoLimiteEsquema[] | null } | null;
}

export interface ColumnaLimite {
  campo: string;
  etiqueta: string;
  tipo: 'decimal' | 'integer';
}

/**
 * Columnas con almacenamiento real en `juego_limites`. El schema del tipo
 * decide cuáles de estas aplican; no puede inventar columnas nuevas.
 */
export const CAMPOS_SOPORTADOS: readonly string[] = ['limite_minimo', 'limite_maximo', 'limite_tiempo'];

const COLUMNAS_FALLBACK: ColumnaLimite[] = [
  { campo: 'limite_minimo', etiqueta: 'Mínimo', tipo: 'decimal' },
  { campo: 'limite_maximo', etiqueta: 'Máximo', tipo: 'decimal' },
];

/**
 * Campos de límite que declara el tipo de un juego.
 *
 * La participación no es una columna de límites: vive en el módulo de
 * participaciones (`source: participaciones`) y no se escribe por acá.
 */
export function camposDeLimiteAdmitidos(juego: JuegoConEsquemaLimites | null | undefined): CampoLimiteEsquema[] {
  const esquema = juego?.tipo?.limites_schema ?? [];

  return esquema.filter(
    (campo) => !!campo?.key && campo.source !== 'participaciones' && CAMPOS_SOPORTADOS.includes(campo.key),
  );
}

/**
 * Columnas de la tabla: la unión de los campos admitidos por los tipos de los
 * juegos cargados. Si el catálogo aún no define ningún esquema, se mantiene la
 * matriz mínima histórica.
 */
export function columnasDeLimites(juegos: JuegoConEsquemaLimites[] | null | undefined): ColumnaLimite[] {
  const columnas = new Map<string, ColumnaLimite>();

  for (const juego of juegos ?? []) {
    for (const campo of camposDeLimiteAdmitidos(juego)) {
      if (columnas.has(campo.key)) continue;
      columnas.set(campo.key, {
        campo: campo.key,
        etiqueta: campo.label || campo.key,
        tipo: campo.type === 'integer' ? 'integer' : 'decimal',
      });
    }
  }

  return columnas.size > 0 ? [...columnas.values()] : COLUMNAS_FALLBACK;
}
