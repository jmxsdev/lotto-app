/**
 * Guardia de acceso del panel de administración.
 *
 * El panel es exclusivo de los roles administrativos: una sesión sin token,
 * sin usuario guardado, con un usuario ilegible o con un rol ajeno a la lista
 * (una taquilla, por ejemplo) no puede ver ninguna página del panel.
 *
 * La regla vive acá, sin DOM ni red, para que se pueda probar de forma
 * determinista, y el script que el layout emite en el head se genera desde
 * esta misma lista de roles y de claves: no hay una segunda copia que pueda
 * quedar desactualizada.
 */

export const ROLES_CON_ACCESO_AL_PANEL: readonly string[] = [
  'super_master',
  'master',
  'banca',
  'grupo',
  'agencia',
  'system_admin',
];

/** Claves de `localStorage` que sostienen la sesión del panel. */
export const CLAVES_DE_SESION_DEL_PANEL: readonly string[] = ['panel_token', 'panel_user'];

export type MotivoDeRechazo = 'sin-token' | 'sin-usuario' | 'usuario-invalido' | 'rol-sin-acceso';

export type DecisionDeAcceso =
  | { autorizado: true; rol: string }
  | { autorizado: false; motivo: MotivoDeRechazo };

/**
 * Decide si la sesión guardada puede ver el panel.
 *
 * El token se valida primero: sin token no hay sesión, haya o no usuario
 * guardado. Después se exige un usuario legible y con un rol de la lista.
 */
export function evaluarAccesoAlPanel(
  token: string | null | undefined,
  usuarioGuardado: string | null | undefined,
): DecisionDeAcceso {
  if (typeof token !== 'string' || token === '') {
    return { autorizado: false, motivo: 'sin-token' };
  }

  if (usuarioGuardado === null || usuarioGuardado === undefined || usuarioGuardado === '') {
    return { autorizado: false, motivo: 'sin-usuario' };
  }

  if (typeof usuarioGuardado !== 'string') {
    return { autorizado: false, motivo: 'usuario-invalido' };
  }

  let usuario: unknown;
  try {
    usuario = JSON.parse(usuarioGuardado);
  } catch {
    return { autorizado: false, motivo: 'usuario-invalido' };
  }

  if (usuario === null || typeof usuario !== 'object' || Array.isArray(usuario)) {
    return { autorizado: false, motivo: 'usuario-invalido' };
  }

  const rol = (usuario as { role?: unknown }).role;
  if (typeof rol !== 'string' || !ROLES_CON_ACCESO_AL_PANEL.includes(rol)) {
    return { autorizado: false, motivo: 'rol-sin-acceso' };
  }

  return { autorizado: true, rol };
}

/**
 * Script de la guardia que el layout emite en el head, antes del cuerpo.
 *
 * Corre de forma sincrónica mientras el navegador todavía está parseando el
 * head: si la sesión no está autorizada, limpia el almacenamiento del panel y
 * reemplaza la URL por `/login` antes de que se pinte contenido protegido.
 * Ante cualquier duda (almacenamiento bloqueado, JSON roto) expulsa: el panel
 * se cierra por defecto.
 */
export function construirScriptGuardiaDeAcceso(): string {
  const roles = JSON.stringify([...ROLES_CON_ACCESO_AL_PANEL]);
  const claves = JSON.stringify([...CLAVES_DE_SESION_DEL_PANEL]);

  return `(function () {
  var ROLES = ${roles};
  var CLAVES = ${claves};
  var token = null;
  var usuarioGuardado = null;

  try {
    token = localStorage.getItem(CLAVES[0]);
    usuarioGuardado = localStorage.getItem(CLAVES[1]);
  } catch (error) {
    token = null;
    usuarioGuardado = null;
  }

  var autorizado = false;

  if (typeof token === 'string' && token !== '') {
    var usuario = null;
    if (typeof usuarioGuardado === 'string' && usuarioGuardado !== '') {
      try { usuario = JSON.parse(usuarioGuardado); } catch (error) { usuario = null; }
    }
    if (usuario !== null && typeof usuario === 'object' && !Array.isArray(usuario)) {
      var rol = usuario.role;
      autorizado = typeof rol === 'string' && ROLES.indexOf(rol) !== -1;
    }
  }

  if (autorizado) return;

  try {
    for (var indice = 0; indice < CLAVES.length; indice += 1) {
      localStorage.removeItem(CLAVES[indice]);
    }
  } catch (error) {}

  window.location.replace('/login');
})();`;
}
