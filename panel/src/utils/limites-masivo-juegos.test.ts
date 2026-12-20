import test from 'node:test';
import assert from 'node:assert/strict';

import { construirPlanDeMasivoPorJuegos, fusionarItemsDeGuardado } from './limites-masivo-juegos.ts';

/**
 * Masivo por juegos: lo que se escribe en la fila especial "Todos los juegos"
 * se aplica a todos los juegos cargados. Solo viajan las celdas con valor
 * (present-fields-only) y cada juego destino recibe únicamente los campos que
 * su tipo declara.
 *
 * Cuando el operador además editó celdas individuales, la fila especial gana
 * en los campos que trae con valor y el resto de las ediciones se conserva.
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

test('construirPlanDeMasivoPorJuegos: la fila de todos los juegos es el origen de las dos monedas', () => {
  const plan = construirPlanDeMasivoPorJuegos({
    juegos: [juego(1), juego(2, esquemaSinTiempo)],
    celdasDeOrigen: [
      { moneda: 'bs', campos: { limite_minimo: 10, limite_maximo: 100, limite_tiempo: 30 } },
      { moneda: 'usd', campos: { limite_minimo: '', limite_maximo: 50, limite_tiempo: '' } },
    ],
  });

  assert.deepEqual(plan.items, [
    { juego_id: 1, moneda: 'bs', limite_minimo: 10, limite_maximo: 100, limite_tiempo: 30 },
    { juego_id: 1, moneda: 'usd', limite_maximo: 50 },
    { juego_id: 2, moneda: 'bs', limite_minimo: 10, limite_maximo: 100 },
    { juego_id: 2, moneda: 'usd', limite_maximo: 50 },
  ]);
  assert.deepEqual(plan.juegosDestino, [1, 2]);
  assert.equal(plan.celdas, 4);
  assert.equal(plan.camposOmitidos, 1, 'solo viaja el tiempo de BS, y el destino no lo declara');
});

test('fusionarItemsDeGuardado: la fila de todos los juegos gana en los campos que trae con valor', () => {
  const items = fusionarItemsDeGuardado({
    itemsDeTodosLosJuegos: [{ juego_id: 1, moneda: 'bs', limite_maximo: 999 }],
    itemsEditados: [{ juego_id: 1, moneda: 'bs', limite_minimo: 5, limite_maximo: 50 }],
  });

  assert.deepEqual(items, [{ juego_id: 1, moneda: 'bs', limite_minimo: 5, limite_maximo: 999 }]);
});

test('fusionarItemsDeGuardado: un campo que la fila especial no trae conserva la edición individual', () => {
  const items = fusionarItemsDeGuardado({
    itemsDeTodosLosJuegos: [{ juego_id: 1, moneda: 'bs', limite_minimo: 10 }],
    itemsEditados: [{ juego_id: 1, moneda: 'bs', limite_minimo: 5, limite_tiempo: 30 }],
  });

  assert.deepEqual(items, [{ juego_id: 1, moneda: 'bs', limite_minimo: 10, limite_tiempo: 30 }]);
});

test('fusionarItemsDeGuardado: la fusión es por juego y moneda, no global', () => {
  const items = fusionarItemsDeGuardado({
    itemsDeTodosLosJuegos: [
      { juego_id: 1, moneda: 'bs', limite_maximo: 999 },
      { juego_id: 2, moneda: 'bs', limite_maximo: 999 },
    ],
    itemsEditados: [{ juego_id: 1, moneda: 'usd', limite_maximo: 50 }],
  });

  assert.deepEqual(items, [
    { juego_id: 1, moneda: 'bs', limite_maximo: 999 },
    { juego_id: 2, moneda: 'bs', limite_maximo: 999 },
    { juego_id: 1, moneda: 'usd', limite_maximo: 50 },
  ]);
});

test('fusionarItemsDeGuardado: una celda editada que la fila especial no cubre se conserva', () => {
  const items = fusionarItemsDeGuardado({
    itemsDeTodosLosJuegos: [{ juego_id: 1, moneda: 'bs', limite_maximo: 999 }],
    itemsEditados: [{ juego_id: 3, moneda: 'usd', limite_minimo: 7 }],
  });

  assert.deepEqual(items, [
    { juego_id: 1, moneda: 'bs', limite_maximo: 999 },
    { juego_id: 3, moneda: 'usd', limite_minimo: 7 },
  ]);
});

test('fusionarItemsDeGuardado: sin fila especial los ítems editados viajan intactos', () => {
  const itemsEditados = [
    { juego_id: 1, moneda: 'bs', limite_minimo: 5 },
    { juego_id: 2, moneda: 'usd', limite_maximo: 50 },
  ];

  const items = fusionarItemsDeGuardado({ itemsDeTodosLosJuegos: [], itemsEditados });

  assert.deepEqual(items, itemsEditados);
});

test('fusionarItemsDeGuardado: sin ediciones individuales los ítems de la fila especial viajan intactos', () => {
  const itemsDeTodosLosJuegos = [
    { juego_id: 1, moneda: 'bs', limite_maximo: 999 },
    { juego_id: 2, moneda: 'bs', limite_maximo: 999 },
  ];

  const items = fusionarItemsDeGuardado({ itemsDeTodosLosJuegos, itemsEditados: [] });

  assert.deepEqual(items, itemsDeTodosLosJuegos);
});

test('fusionarItemsDeGuardado: cada celda produce un solo ítem', () => {
  const items = fusionarItemsDeGuardado({
    itemsDeTodosLosJuegos: [
      { juego_id: 1, moneda: 'bs', limite_minimo: 10 },
      { juego_id: 1, moneda: 'usd', limite_minimo: 20 },
    ],
    itemsEditados: [
      { juego_id: 1, moneda: 'bs', limite_maximo: 100 },
      { juego_id: 1, moneda: 'usd', limite_maximo: 200 },
    ],
  });

  assert.equal(items.length, 2);
  assert.deepEqual(items.map((item) => `${item.juego_id}:${item.moneda}`), ['1:bs', '1:usd']);
});

test('fusionarItemsDeGuardado: no muta los ítems recibidos', () => {
  const itemsDeTodosLosJuegos = [{ juego_id: 1, moneda: 'bs', limite_maximo: 999 }];
  const itemsEditados = [{ juego_id: 1, moneda: 'bs', limite_maximo: 50, limite_minimo: 5 }];

  fusionarItemsDeGuardado({ itemsDeTodosLosJuegos, itemsEditados });

  assert.deepEqual(itemsDeTodosLosJuegos, [{ juego_id: 1, moneda: 'bs', limite_maximo: 999 }]);
  assert.deepEqual(itemsEditados, [{ juego_id: 1, moneda: 'bs', limite_maximo: 50, limite_minimo: 5 }]);
});

test('fusionarItemsDeGuardado: el cero de la fila especial también gana', () => {
  const items = fusionarItemsDeGuardado({
    itemsDeTodosLosJuegos: [{ juego_id: 1, moneda: 'bs', limite_tiempo: 0 }],
    itemsEditados: [{ juego_id: 1, moneda: 'bs', limite_tiempo: 45 }],
  });

  assert.deepEqual(items, [{ juego_id: 1, moneda: 'bs', limite_tiempo: 0 }]);
});

test('fusionarItemsDeGuardado: el plan de la fila especial se fusiona con las ediciones', () => {
  const plan = construirPlanDeMasivoPorJuegos({
    juegos: [juego(1), juego(2, esquemaSinTiempo)],
    celdasDeOrigen: [{ moneda: 'bs', campos: { limite_minimo: 10, limite_maximo: 100, limite_tiempo: 30 } }],
  });

  const items = fusionarItemsDeGuardado({
    itemsDeTodosLosJuegos: plan.items,
    itemsEditados: [{ juego_id: 2, moneda: 'bs', limite_maximo: 50, limite_tiempo: 99 }],
  });

  assert.deepEqual(items, [
    { juego_id: 1, moneda: 'bs', limite_minimo: 10, limite_maximo: 100, limite_tiempo: 30 },
    { juego_id: 2, moneda: 'bs', limite_minimo: 10, limite_maximo: 100, limite_tiempo: 99 },
  ]);
});

