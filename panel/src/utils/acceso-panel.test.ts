import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';

import {
  CLAVES_DE_SESION_DEL_PANEL,
  ROLES_CON_ACCESO_AL_PANEL,
  construirScriptGuardiaDeAcceso,
  evaluarAccesoAlPanel,
} from './acceso-panel.ts';

const TOKEN = 'token-de-sesion';

function usuarioGuardado(rol: unknown): string {
  return JSON.stringify({ id: 7, name: 'Operadora', role: rol });
}

interface SesionSimulada {
  token?: string | null;
  usuario?: string;
  almacenamientoBloqueado?: boolean;
}

interface EfectosDeLaGuardia {
  borrados: string[];
  redirecciones: string[];
  almacenamiento: Map<string, string>;
}

/** Corre el script que se emite en el layout, con un localStorage de mentira. */
function ejecutarGuardia(sesion: SesionSimulada): EfectosDeLaGuardia {
  const almacenamiento = new Map<string, string>();
  if (typeof sesion.token === 'string') almacenamiento.set('panel_token', sesion.token);
  if (typeof sesion.usuario === 'string') almacenamiento.set('panel_user', sesion.usuario);

  const borrados: string[] = [];
  const redirecciones: string[] = [];

  const localStorage = {
    getItem(clave: string): string | null {
      if (sesion.almacenamientoBloqueado) throw new Error('almacenamiento bloqueado');
      return almacenamiento.has(clave) ? almacenamiento.get(clave)! : null;
    },
    removeItem(clave: string): void {
      borrados.push(clave);
      almacenamiento.delete(clave);
    },
  };

  const window = {
    location: {
      replace(destino: string): void {
        redirecciones.push(destino);
      },
    },
  };

  vm.runInNewContext(construirScriptGuardiaDeAcceso(), { window, localStorage });

  return { borrados, redirecciones, almacenamiento };
}

test('evaluarAccesoAlPanel: cada rol administrativo con token entra', () => {
  for (const rol of ROLES_CON_ACCESO_AL_PANEL) {
    const decision = evaluarAccesoAlPanel(TOKEN, usuarioGuardado(rol));
    assert.deepEqual(decision, { autorizado: true, rol }, `el rol ${rol} debe entrar`);
  }
});

test('evaluarAccesoAlPanel: los roles del panel son los seis de administración', () => {
  assert.deepEqual(
    [...ROLES_CON_ACCESO_AL_PANEL].sort(),
    ['agencia', 'banca', 'grupo', 'master', 'super_master', 'system_admin'],
  );
});

test('evaluarAccesoAlPanel: sin token no entra nadie, haya usuario o no', () => {
  assert.deepEqual(evaluarAccesoAlPanel(null, usuarioGuardado('super_master')), {
    autorizado: false,
    motivo: 'sin-token',
  });
  assert.deepEqual(evaluarAccesoAlPanel(undefined, usuarioGuardado('super_master')), {
    autorizado: false,
    motivo: 'sin-token',
  });
  assert.deepEqual(evaluarAccesoAlPanel('', usuarioGuardado('super_master')), {
    autorizado: false,
    motivo: 'sin-token',
  });
});

test('evaluarAccesoAlPanel: con token pero sin usuario guardado no entra', () => {
  assert.deepEqual(evaluarAccesoAlPanel(TOKEN, null), { autorizado: false, motivo: 'sin-usuario' });
  assert.deepEqual(evaluarAccesoAlPanel(TOKEN, ''), { autorizado: false, motivo: 'sin-usuario' });
  assert.deepEqual(evaluarAccesoAlPanel(TOKEN, undefined), { autorizado: false, motivo: 'sin-usuario' });
});

test('evaluarAccesoAlPanel: un usuario guardado ilegible no entra', () => {
  for (const ilegible of ['{no es json', '"texto"', '42', 'null', '[]']) {
    assert.deepEqual(
      evaluarAccesoAlPanel(TOKEN, ilegible),
      { autorizado: false, motivo: 'usuario-invalido' },
      `el valor ${ilegible} no puede habilitar el panel`,
    );
  }
});

test('evaluarAccesoAlPanel: la taquilla y cualquier rol ajeno al panel no entran', () => {
  for (const rol of ['taquilla', 'operador', 'SUPER_MASTER', '', 'super master']) {
    assert.deepEqual(
      evaluarAccesoAlPanel(TOKEN, usuarioGuardado(rol)),
      { autorizado: false, motivo: 'rol-sin-acceso' },
      `el rol ${rol} no debe entrar`,
    );
  }
});

test('evaluarAccesoAlPanel: un usuario sin rol legible no entra', () => {
  for (const rol of [undefined, null, 3, { nombre: 'master' }]) {
    assert.deepEqual(
      evaluarAccesoAlPanel(TOKEN, usuarioGuardado(rol)),
      { autorizado: false, motivo: 'rol-sin-acceso' },
    );
  }
});

test('guardia del layout: una sesión administrativa sigue intacta y no redirige', () => {
  for (const rol of ROLES_CON_ACCESO_AL_PANEL) {
    const efectos = ejecutarGuardia({ token: TOKEN, usuario: usuarioGuardado(rol) });

    assert.deepEqual(efectos.redirecciones, [], `el rol ${rol} no debe ser expulsado`);
    assert.deepEqual(efectos.borrados, [], `la sesión de ${rol} no debe borrarse`);
    assert.equal(efectos.almacenamiento.get('panel_token'), TOKEN);
  }
});

test('guardia del layout: sin token limpia la sesión del panel y manda al login', () => {
  const efectos = ejecutarGuardia({ usuario: usuarioGuardado('super_master') });

  assert.deepEqual(efectos.redirecciones, ['/login']);
  assert.deepEqual([...efectos.borrados].sort(), [...CLAVES_DE_SESION_DEL_PANEL].sort());
  assert.equal(efectos.almacenamiento.size, 0);
});

test('guardia del layout: una taquilla con token robado no ve el panel', () => {
  const efectos = ejecutarGuardia({ token: TOKEN, usuario: usuarioGuardado('taquilla') });

  assert.deepEqual(efectos.redirecciones, ['/login']);
  assert.deepEqual([...efectos.borrados].sort(), [...CLAVES_DE_SESION_DEL_PANEL].sort());
  assert.equal(efectos.almacenamiento.size, 0);
});

test('guardia del layout: un usuario guardado corrupto tampoco ve el panel', () => {
  const efectos = ejecutarGuardia({ token: TOKEN, usuario: '{no es json' });

  assert.deepEqual(efectos.redirecciones, ['/login']);
  assert.equal(efectos.almacenamiento.size, 0);
});

test('guardia del layout: si el almacenamiento está bloqueado se expulsa igual', () => {
  const efectos = ejecutarGuardia({ token: TOKEN, usuario: usuarioGuardado('master'), almacenamientoBloqueado: true });

  assert.deepEqual(efectos.redirecciones, ['/login']);
});

test('guardia del layout: el script decide exactamente lo que decide la regla', () => {
  const casos: { token: string | null; usuario: string | null }[] = [
    { token: TOKEN, usuario: usuarioGuardado('master') },
    { token: TOKEN, usuario: usuarioGuardado('taquilla') },
    { token: TOKEN, usuario: null },
    { token: TOKEN, usuario: '{no es json' },
    { token: null, usuario: usuarioGuardado('super_master') },
    { token: '', usuario: usuarioGuardado('system_admin') },
  ];

  for (const caso of casos) {
    const decision = evaluarAccesoAlPanel(caso.token, caso.usuario);
    const efectos = ejecutarGuardia({ token: caso.token, usuario: caso.usuario ?? undefined });

    assert.equal(
      efectos.redirecciones.length === 0,
      decision.autorizado,
      `token=${caso.token} usuario=${caso.usuario}: la guardia y la regla deben coincidir`,
    );
  }
});

test('guardia del layout: el script lleva los roles y las claves de la regla', () => {
  const script = construirScriptGuardiaDeAcceso();

  for (const rol of ROLES_CON_ACCESO_AL_PANEL) {
    assert.ok(script.includes(`"${rol}"`), `el script debe conocer el rol ${rol}`);
  }
  for (const clave of CLAVES_DE_SESION_DEL_PANEL) {
    assert.ok(script.includes(`"${clave}"`), `el script debe limpiar ${clave}`);
  }
  assert.ok(!script.includes('</script'), 'el script no puede cerrar su propia etiqueta');
});

test('AdminLayout: la guardia se emite en el head, antes del cuerpo', () => {
  const fuente = readFileSync(new URL('../layouts/AdminLayout.astro', import.meta.url), 'utf8');

  const emision = fuente.indexOf('set:html={construirScriptGuardiaDeAcceso()}');
  const cuerpo = fuente.indexOf('<body>');

  assert.ok(emision !== -1, 'el layout debe emitir el script de la guardia');
  assert.ok(cuerpo !== -1, 'el layout debe tener cuerpo');
  assert.ok(emision < cuerpo, 'la guardia debe emitirse antes del cuerpo para no mostrar contenido protegido');

  const etiqueta = fuente.slice(fuente.lastIndexOf('<script', emision), emision);
  assert.match(etiqueta, /is:inline/, 'sin is:inline el script se difiere y el contenido protegido llega a pintarse');
});

test('los roles con acceso al panel son los mismos que valida el login', () => {
  const fuente = readFileSync(new URL('../pages/login.astro', import.meta.url), 'utf8');
  const declaracion = /const ROLES_PERMITIDOS = \[([^\]]*)\]/.exec(fuente);

  assert.ok(declaracion, 'login.astro debe seguir declarando ROLES_PERMITIDOS');

  const rolesDelLogin = declaracion[1]
    .split(',')
    .map((rol) => rol.trim().replace(/^['"]|['"]$/g, ''))
    .filter((rol) => rol !== '');

  assert.deepEqual([...ROLES_CON_ACCESO_AL_PANEL].sort(), rolesDelLogin.sort());
});
