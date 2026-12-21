import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

import { nombreDeEntidadDeUsuario } from './usuarios-entidad.ts';

/**
 * Columna "Entidad" de la tabla de usuarios.
 *
 * La API publica `banca`, `grupo` y `taquilla` del usuario, y además la
 * relación anidada `operador.entidad` (el `morphTo` del operador). Un
 * super_master o un master no tienen niveles de negocio, así que las tres
 * primeras vienen `null` y solo la entidad del operador los nombra.
 */

const LOCALES = new Map<number, string>([
  [7, 'Local Siete'],
  [8, 'Local Ocho'],
]);

const SIN_LOCALES = new Map<number, string>();

test('nombreDeEntidadDeUsuario: un usuario de agencia muestra el nombre de su local', () => {
  assert.equal(
    nombreDeEntidadDeUsuario({ id: 1, agencia_id: 7 }, LOCALES),
    'Local Siete',
  );
});

test('nombreDeEntidadDeUsuario: con agencia_id no se consultan taquilla, grupo ni banca', () => {
  assert.equal(
    nombreDeEntidadDeUsuario(
      { id: 1, agencia_id: 7, taquilla: { name: 'Taquilla' }, grupo: { name: 'Grupo' }, banca: { name: 'Banca' } },
      LOCALES,
    ),
    'Local Siete',
  );
});

test('nombreDeEntidadDeUsuario: un local que no está en la lista cae a la entidad del operador', () => {
  assert.equal(
    nombreDeEntidadDeUsuario(
      { id: 1, agencia_id: 99, operador: { entidad: { name: 'Local Nueve' } } },
      LOCALES,
    ),
    'Local Nueve',
  );
});

test('nombreDeEntidadDeUsuario: un master sin niveles de negocio se nombra por su entidad de operador', () => {
  assert.equal(
    nombreDeEntidadDeUsuario(
      {
        id: 2,
        role: 'master',
        banca: null,
        grupo: null,
        taquilla: null,
        operador: { entidad: { id: 4, name: 'Master Norte' } },
      },
      SIN_LOCALES,
    ),
    'Master Norte',
  );
});

test('nombreDeEntidadDeUsuario: un super_master sin niveles de negocio se nombra por su entidad de operador', () => {
  assert.equal(
    nombreDeEntidadDeUsuario(
      { id: 3, role: 'super_master', operador: { entidad: { name: 'Super Master Sur' } } },
      SIN_LOCALES,
    ),
    'Super Master Sur',
  );
});

test('nombreDeEntidadDeUsuario: la taquilla manda sobre grupo y banca', () => {
  assert.equal(
    nombreDeEntidadDeUsuario(
      { id: 4, taquilla: { name: 'Taquilla Uno' }, grupo: { name: 'Grupo Uno' }, banca: { name: 'Banca Uno' } },
      SIN_LOCALES,
    ),
    'Taquilla Uno',
  );
});

test('nombreDeEntidadDeUsuario: el grupo manda sobre banca', () => {
  assert.equal(
    nombreDeEntidadDeUsuario({ id: 5, grupo: { name: 'Grupo Dos' }, banca: { name: 'Banca Dos' } }, SIN_LOCALES),
    'Grupo Dos',
  );
});

test('nombreDeEntidadDeUsuario: sin taquilla ni grupo queda la banca', () => {
  assert.equal(
    nombreDeEntidadDeUsuario({ id: 6, banca: { name: 'Banca Tres' } }, SIN_LOCALES),
    'Banca Tres',
  );
});

test('nombreDeEntidadDeUsuario: un nombre vacío en un nivel cae al siguiente recurso', () => {
  assert.equal(
    nombreDeEntidadDeUsuario({ id: 7, taquilla: { name: '' }, grupo: { name: 'Grupo Cuatro' } }, SIN_LOCALES),
    'Grupo Cuatro',
  );
});

test('nombreDeEntidadDeUsuario: la entidad del operador es el último recurso antes del guion', () => {
  assert.equal(
    nombreDeEntidadDeUsuario(
      { id: 8, banca: { name: '' }, operador: { entidad: { name: 'Master Este' } } },
      SIN_LOCALES,
    ),
    'Master Este',
  );
});

test('nombreDeEntidadDeUsuario: sin ninguna entidad el usuario muestra el guion', () => {
  for (const usuario of [
    { id: 9 },
    { id: 9, agencia_id: 99 },
    { id: 9, banca: null, grupo: null, taquilla: null },
    { id: 9, operador: null },
    { id: 9, operador: {} },
    { id: 9, operador: { entidad: null } },
    { id: 9, operador: { entidad: { name: '' } } },
  ]) {
    assert.equal(
      nombreDeEntidadDeUsuario(usuario, SIN_LOCALES),
      '—',
      `el usuario ${JSON.stringify(usuario)} no tiene entidad para mostrar`,
    );
  }
});

test('nombreDeEntidadDeUsuario: un usuario nulo o indefinido no rompe la tabla', () => {
  assert.equal(nombreDeEntidadDeUsuario(null, SIN_LOCALES), '—');
  assert.equal(nombreDeEntidadDeUsuario(undefined, SIN_LOCALES), '—');
});

test('nombreDeEntidadDeUsuario: no muta el usuario ni la lista de locales', () => {
  const usuario = { id: 10, agencia_id: 7, operador: { entidad: { name: 'Local Siete' } } };
  const locales = new Map(LOCALES);

  nombreDeEntidadDeUsuario(usuario, locales);

  assert.deepEqual(usuario, { id: 10, agencia_id: 7, operador: { entidad: { name: 'Local Siete' } } });
  assert.deepEqual([...locales.entries()], [...LOCALES.entries()]);
});

test('usuarios.astro: la columna Entidad sale del helper', () => {
  const fuente = readFileSync(new URL('../pages/usuarios.astro', import.meta.url), 'utf8');

  assert.ok(
    fuente.includes('nombreDeEntidadDeUsuario'),
    'la página de usuarios debe resolver la entidad con el helper',
  );
  assert.equal(
    fuente.includes("u.taquilla?.name || u.grupo?.name || u.banca?.name || '—'"),
    false,
    'la página no puede seguir resolviendo la entidad en línea',
  );
});
