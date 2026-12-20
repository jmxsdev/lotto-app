import test from 'node:test';
import assert from 'node:assert/strict';

import { construirPlanDeMasivoPorJuegos } from './limites-masivo-juegos.ts';

/**
 * Masivo por juegos: la configuración de un juego origen se copia a todos los
 * juegos cargados. Solo viajan las celdas con valor (present-fields-only) y
 * cada juego destino recibe únicamente los campos que su tipo declara.
 */

const esquemaCompleto = [
  { key: 'limite_minimo', label: 'Mínimo', type: 'decimal' },
  { key: 'limite_maximo', label: 'Máximo', type: 'decimal' },
  { key: 'limite_tiempo', label: 'Tiempo', type: 'integer' },
];

const esquemaSinTiempo = [
  { key: 'limite_minimo', label: 'Mínimo', type: 'decimal' },
  { key: 'limite_maximo', label: 'Máximo', type: 'decimal' },
];

function juego(id: number, esquema: unknown = esquemaCompleto) {
  return { id, name: `Juego ${id}`, tipo: { limites_schema: esquema } };
}

test('construirPlanDeMasivoPorJuegos: copia las celdas con valor a todos los juegos', () => {
  const plan = construirPlanDeMasivoPorJuegos({
    juegos: [juego(1), juego(2), juego(3)],
    celdasDeOrigen: [{ moneda: 'bs', campos: { limite_minimo: 10, limite_maximo: 100 } }],
  });

  assert.deepEqual(plan.items, [
    { juego_id: 1, moneda: 'bs', limite_minimo: 10, limite_maximo: 100 },
    { juego_id: 2, moneda: 'bs', limite_minimo: 10, limite_maximo: 100 },
    { juego_id: 3, moneda: 'bs', limite_minimo: 10, limite_maximo: 100 },
  ]);
  assert.deepEqual(plan.juegosDestino, [1, 2, 3]);
  assert.equal(plan.celdas, 3);
});

test('construirPlanDeMasivoPorJuegos: una celda vacía no se copia a ningún juego', () => {
  const plan = construirPlanDeMasivoPorJuegos({
    juegos: [juego(1), juego(2)],
    celdasDeOrigen: [
      { moneda: 'bs', campos: { limite_minimo: 10, limite_maximo: '' } },
      { moneda: 'usd', campos: { limite_minimo: null, limite_maximo: undefined } },
    ],
  });

  assert.deepEqual(plan.items, [
    { juego_id: 1, moneda: 'bs', limite_minimo: 10 },
    { juego_id: 2, moneda: 'bs', limite_minimo: 10 },
  ]);
  assert.equal(plan.celdas, 2);
});

test('construirPlanDeMasivoPorJuegos: un cero es un valor y viaja', () => {
  const plan = construirPlanDeMasivoPorJuegos({
    juegos: [juego(1), juego(2)],
    celdasDeOrigen: [{ moneda: 'usd', campos: { limite_minimo: 0 } }],
  });

  assert.deepEqual(plan.items, [
    { juego_id: 1, moneda: 'usd', limite_minimo: 0 },
    { juego_id: 2, moneda: 'usd', limite_minimo: 0 },
  ]);
});

test('construirPlanDeMasivoPorJuegos: cada destino recibe solo los campos que su tipo declara', () => {
  const plan = construirPlanDeMasivoPorJuegos({
    juegos: [juego(1), juego(2, esquemaSinTiempo)],
    celdasDeOrigen: [{ moneda: 'bs', campos: { limite_minimo: 10, limite_maximo: 100, limite_tiempo: 30 } }],
  });

  assert.deepEqual(plan.items, [
    { juego_id: 1, moneda: 'bs', limite_minimo: 10, limite_maximo: 100, limite_tiempo: 30 },
    { juego_id: 2, moneda: 'bs', limite_minimo: 10, limite_maximo: 100 },
  ]);
  assert.equal(plan.camposOmitidos, 1, 'el tiempo que el destino no declara se omite y se cuenta');
});

test('construirPlanDeMasivoPorJuegos: un destino sin ningún campo admitido queda sin escritura', () => {
  const plan = construirPlanDeMasivoPorJuegos({
    juegos: [juego(1), juego(2, [{ key: 'limite_tiempo', label: 'Tiempo', type: 'integer' }]), juego(3, null)],
    celdasDeOrigen: [{ moneda: 'bs', campos: { limite_minimo: 10, limite_maximo: 100 } }],
  });

  assert.deepEqual(plan.items, [{ juego_id: 1, moneda: 'bs', limite_minimo: 10, limite_maximo: 100 }]);
  assert.deepEqual(plan.juegosDestino, [1]);
  assert.deepEqual(plan.juegosSinEscritura, [2, 3]);
  assert.equal(plan.camposOmitidos, 4, 'dos campos omitidos por cada destino que no los admite');
});

test('construirPlanDeMasivoPorJuegos: un juego sin tipo no recibe campos que no declara', () => {
  const plan = construirPlanDeMasivoPorJuegos({
    juegos: [juego(1), { id: 2, name: 'Juego 2' }],
    celdasDeOrigen: [{ moneda: 'bs', campos: { limite_maximo: 100 } }],
  });

  assert.deepEqual(plan.juegosDestino, [1]);
  assert.deepEqual(plan.juegosSinEscritura, [2]);
});

test('construirPlanDeMasivoPorJuegos: un origen sin celdas con valor no produce ítems', () => {
  const plan = construirPlanDeMasivoPorJuegos({
    juegos: [juego(1), juego(2)],
    celdasDeOrigen: [{ moneda: 'bs', campos: {} }, { moneda: 'usd', campos: { limite_maximo: '' } }],
  });

  assert.deepEqual(plan.items, []);
  assert.deepEqual(plan.juegosDestino, []);
  assert.deepEqual(plan.juegosSinEscritura, [1, 2]);
  assert.equal(plan.celdas, 0);
  assert.equal(plan.camposOmitidos, 0);
});

test('construirPlanDeMasivoPorJuegos: un campo sin almacenamiento no viaja', () => {
  const plan = construirPlanDeMasivoPorJuegos({
    juegos: [juego(1), juego(2)],
    celdasDeOrigen: [{ moneda: 'bs', campos: { fraccion: 3, limite_maximo: 100 } }],
  });

  assert.deepEqual(plan.items, [
    { juego_id: 1, moneda: 'bs', limite_maximo: 100 },
    { juego_id: 2, moneda: 'bs', limite_maximo: 100 },
  ]);
});

test('construirPlanDeMasivoPorJuegos: no muta los datos recibidos', () => {
  const juegos = [juego(1), juego(2)];
  const celdasDeOrigen = [{ moneda: 'bs', campos: { limite_maximo: 100 } }];

  construirPlanDeMasivoPorJuegos({ juegos, celdasDeOrigen });

  assert.deepEqual(juegos, [juego(1), juego(2)]);
  assert.deepEqual(celdasDeOrigen, [{ moneda: 'bs', campos: { limite_maximo: 100 } }]);
});

test('construirPlanDeMasivoPorJuegos: cuenta las celdas de las dos monedas en cada juego', () => {
  const plan = construirPlanDeMasivoPorJuegos({
    juegos: [juego(1), juego(2)],
    celdasDeOrigen: [
      { moneda: 'bs', campos: { limite_maximo: 100 } },
      { moneda: 'usd', campos: { limite_maximo: 50 } },
    ],
  });

  assert.equal(plan.celdas, 4);
  assert.deepEqual(plan.items.map((item) => `${item.juego_id}:${item.moneda}`), ['1:bs', '1:usd', '2:bs', '2:usd']);
});

test('construirPlanDeMasivoPorJuegos: sin juegos cargados no hay nada que escribir', () => {
  const plan = construirPlanDeMasivoPorJuegos({
    juegos: [],
    celdasDeOrigen: [{ moneda: 'bs', campos: { limite_maximo: 100 } }],
  });

  assert.deepEqual(plan.items, []);
  assert.deepEqual(plan.juegosDestino, []);
  assert.equal(plan.celdas, 0);
});
