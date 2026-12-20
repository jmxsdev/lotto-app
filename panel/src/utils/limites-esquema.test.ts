import test from 'node:test';
import assert from 'node:assert/strict';

import { camposDeLimiteAdmitidos, columnasDeLimites } from './limites-esquema.ts';

/**
 * Reglas de esquema de límites por tipo de juego.
 *
 * `columnasDeLimites` reemplaza a la función interna `columnasDe` de la tabla:
 * estos casos fijan el comportamiento que la tabla ya tenía (unión de campos
 * soportados, sin participaciones, con fallback histórico).
 */

const esquemaCompleto = [
  { key: 'limite_minimo', label: 'Mínimo', type: 'decimal' },
  { key: 'limite_maximo', label: 'Máximo', type: 'decimal' },
  { key: 'porcentaje_participacion', label: '% Participación', type: 'decimal', source: 'participaciones' },
  { key: 'limite_tiempo', label: 'Tiempo', type: 'integer' },
];

test('camposDeLimiteAdmitidos: el tipo declara qué campos de límite admite', () => {
  assert.deepEqual(
    camposDeLimiteAdmitidos({ id: 7, tipo: { limites_schema: esquemaCompleto } }).map((campo) => campo.key),
    ['limite_minimo', 'limite_maximo', 'limite_tiempo'],
  );
});

test('camposDeLimiteAdmitidos: la participación no es un campo de límite', () => {
  const campos = camposDeLimiteAdmitidos({
    id: 7,
    tipo: { limites_schema: [{ key: 'porcentaje_participacion', label: '% Participación', source: 'participaciones' }] },
  });

  assert.deepEqual(campos, []);
});

test('camposDeLimiteAdmitidos: una clave sin almacenamiento no se admite', () => {
  const campos = camposDeLimiteAdmitidos({
    id: 7,
    tipo: { limites_schema: [{ key: 'fraccion', label: 'Fracción' }, { key: 'limite_maximo', label: 'Máximo' }] },
  });

  assert.deepEqual(campos.map((campo) => campo.key), ['limite_maximo']);
});

test('camposDeLimiteAdmitidos: un juego sin tipo o sin esquema no declara campos', () => {
  for (const juego of [{ id: 7 }, { id: 7, tipo: null }, { id: 7, tipo: { limites_schema: null } }, { id: 7, tipo: { limites_schema: [] } }]) {
    assert.deepEqual(camposDeLimiteAdmitidos(juego), [], `el juego ${JSON.stringify(juego)} no declara campos`);
  }
});

test('columnasDeLimites: la tabla muestra la unión de los campos de todos los juegos', () => {
  const columnas = columnasDeLimites([
    { id: 1, tipo: { limites_schema: [{ key: 'limite_maximo', label: 'Máximo', type: 'decimal' }] } },
    { id: 2, tipo: { limites_schema: esquemaCompleto } },
  ]);

  assert.deepEqual(columnas, [
    { campo: 'limite_maximo', etiqueta: 'Máximo', tipo: 'decimal' },
    { campo: 'limite_minimo', etiqueta: 'Mínimo', tipo: 'decimal' },
    { campo: 'limite_tiempo', etiqueta: 'Tiempo', tipo: 'integer' },
  ]);
});

test('columnasDeLimites: un campo repetido se muestra una sola vez', () => {
  const columnas = columnasDeLimites([
    { id: 1, tipo: { limites_schema: [{ key: 'limite_maximo', label: 'Máximo', type: 'decimal' }] } },
    { id: 2, tipo: { limites_schema: [{ key: 'limite_maximo', label: 'Tope', type: 'decimal' }] } },
  ]);

  assert.deepEqual(columnas, [{ campo: 'limite_maximo', etiqueta: 'Máximo', tipo: 'decimal' }]);
});

test('columnasDeLimites: sin esquema en el catálogo se mantiene la matriz mínima histórica', () => {
  assert.deepEqual(columnasDeLimites([{ id: 1 }, { id: 2, tipo: null }]), [
    { campo: 'limite_minimo', etiqueta: 'Mínimo', tipo: 'decimal' },
    { campo: 'limite_maximo', etiqueta: 'Máximo', tipo: 'decimal' },
  ]);
});

test('columnasDeLimites: un esquema que solo declara participaciones cae al fallback', () => {
  const columnas = columnasDeLimites([
    { id: 1, tipo: { limites_schema: [{ key: 'porcentaje_participacion', label: '% Participación', source: 'participaciones' }] } },
  ]);

  assert.deepEqual(columnas.map((columna) => columna.campo), ['limite_minimo', 'limite_maximo']);
});
