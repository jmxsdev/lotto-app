/**
 * Columna "Entidad" de la tabla de usuarios.
 *
 * La API publica, por usuario, las relaciones de negocio `banca`, `grupo` y
 * `taquilla`, y además la relación anidada `operador.entidad` (el `morphTo`
 * del operador, que resuelve a `super_master` o `master`).
 *
 * Un super_master o un master no tienen niveles de negocio, así que las tres
 * primeras vienen `null` y solo la entidad del operador los nombra. Por eso el
 * nombre de la entidad del operador es el último recurso antes del guion.
 *
 * Todo el mapeo vive acá, sin DOM ni red, para poder probarlo de forma
 * determinista.
 */

/** Entidad de negocio nombrable dentro de un usuario. */
export interface EntidadNombrada {
  name?: string | null;
}

/** Usuario tal como llega del endpoint de listado. */
export interface UsuarioConEntidad {
  id?: number;
  role?: string | null;
  agencia_id?: number | null;
  banca?: EntidadNombrada | null;
  grupo?: EntidadNombrada | null;
  taquilla?: EntidadNombrada | null;
  operador?: { entidad?: EntidadNombrada | null } | null;
}

/** Lo que se muestra cuando el usuario no tiene ninguna entidad para mostrar. */
const SIN_ENTIDAD = '—';

/**
 * Nombre de la entidad de un usuario, para la columna "Entidad".
 *
 * Un usuario con `agencia_id` se nombra por su local: la lista de locales ya
 * cargada manda, y si ese local no está en la lista cae a la entidad del
 * operador. Sin `agencia_id` mandan los niveles de negocio, de la hoja hacia
 * la raíz (taquilla, grupo, banca), y solo cuando ninguno trae nombre se usa
 * la entidad del operador.
 */
export function nombreDeEntidadDeUsuario(
  usuario: UsuarioConEntidad | null | undefined,
  nombreDeLocalPorId: Map<number, string>,
): string {
  const idDeAgencia = usuario?.agencia_id;

  const porNivelDeNegocio = idDeAgencia
    ? nombreDeLocalPorId.get(idDeAgencia)
    : (usuario?.taquilla?.name || usuario?.grupo?.name || usuario?.banca?.name);

  return porNivelDeNegocio || usuario?.operador?.entidad?.name || SIN_ENTIDAD;
}
