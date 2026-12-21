import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

import {
  agregarMatrizDeAlcance,
  celdasMixtasTocadas,
  construirCuerpoDeEntidad,
  construirCuerpoMasivo,
  etiquetaDeNivel,
  impactoDeGuardadoMasivo,
  motivoCompleto,
  nivelInicialDeLimites,
  nivelesConGuardadoMasivo,
  puedeEscribirLimites,
  puedeVerLimites,
  rotuloMasivoDeNivel,
  tipoDeNivel,
  type NivelAlcance,
  type TipoEntidadLimites,
} from './limites-alcance.ts';

/**
 * Matriz de roles que el backend prueba por HTTP (`MatrizDeRolesDeLimitesTest`).
 * Contrastarla acá evita que el panel y la API diverjan en silencio.
 */
const MATRIZ = JSON.parse(
  readFileSync(new URL('./matriz-roles-limites.json', import.meta.url), 'utf8'),
) as {
  tipos_de_entidad: TipoEntidadLimites[];
  roles: Record<string, { ver: boolean; escribe: Record<TipoEntidadLimites, boolean> }>;
};

const ROLES = Object.keys(MATRIZ.roles);
const TIPOS = MATRIZ.tipos_de_entidad;

test('la matriz de roles del panel coincide con el contrato verificado contra la API', () => {
  for (const rol of ROLES) {
    assert.equal(
      puedeVerLimites(rol),
      MATRIZ.roles[rol].ver,
      `el rol ${rol} ${MATRIZ.roles[rol].ver ? 'debe ver' : 'no debe ver'} los límites`,
    );

    for (const tipo of TIPOS) {
      assert.equal(
        puedeEscribirLimites(rol, tipo),
        MATRIZ.roles[rol].escribe[tipo],
        `rol ${rol} sobre ${tipo}: el contrato dice ${MATRIZ.roles[rol].escribe[tipo]}`,
      );
    }
  }
});

test('puedeVerLimites: un rol fuera del contrato no ve límites', () => {
  for (const rol of ['operador', '', null, undefined]) {
    assert.equal(puedeVerLimites(rol), false, `el rol ${String(rol)} no debe ver límites`);
  }
});

test('puedeEscribirLimites: un tipo de entidad fuera de catálogo no habilita escritura', () => {
  assert.equal(puedeEscribirLimites('super_master', 'consorcio' as TipoEntidadLimites), false);
  assert.equal(puedeEscribirLimites(null, 'banca'), false);
});

test('nivelesConGuardadoMasivo: la API lee y escribe de forma masiva los cinco niveles, en orden de jerarquía', () => {
  assert.deepEqual(nivelesConGuardadoMasivo(), ['masters', 'bancas', 'grupos', 'agencias', 'taquillas']);
});

test('tipoDeNivel: cada nivel plural resuelve su tipo de entidad', () => {
  assert.equal(tipoDeNivel('masters'), 'master');
  assert.equal(tipoDeNivel('bancas'), 'banca');
  assert.equal(tipoDeNivel('grupos'), 'grupo');
  assert.equal(tipoDeNivel('taquillas'), 'taquilla');
  assert.equal(tipoDeNivel('agencias'), 'agencia');
});

test('nivelInicialDeLimites: cada rol arranca en el primer hijo de su nivel', () => {
  assert.equal(nivelInicialDeLimites('super_master'), 'masters');
  assert.equal(nivelInicialDeLimites('master'), 'bancas');
  assert.equal(nivelInicialDeLimites('banca'), 'grupos');
  assert.equal(nivelInicialDeLimites('grupo'), 'agencias');
  assert.equal(nivelInicialDeLimites('agencia'), 'taquillas');
});

test('nivelInicialDeLimites: el principal de sistema, sin hijo, arranca en bancas', () => {
  assert.equal(nivelInicialDeLimites('system_admin'), 'bancas');
});

test('nivelInicialDeLimites: un rol fuera del contrato arranca en bancas', () => {
  for (const rol of ['taquilla', 'operador', '', null, undefined]) {
    assert.equal(nivelInicialDeLimites(rol), 'bancas', `el rol ${String(rol)} arranca en bancas`);
  }
});

test('nivelInicialDeLimites: el scope de la URL manda sobre el nivel del rol', () => {
  assert.equal(nivelInicialDeLimites('super_master', 'taquillas'), 'taquillas');
  assert.equal(nivelInicialDeLimites('master', 'masters'), 'masters');
  assert.equal(nivelInicialDeLimites('agencia', 'bancas'), 'bancas');
  assert.equal(nivelInicialDeLimites('system_admin', 'grupos'), 'grupos');
});

test('nivelInicialDeLimites: un scope de URL inválido cae al nivel del rol', () => {
  assert.equal(nivelInicialDeLimites('super_master', 'invalido'), 'masters');
  assert.equal(nivelInicialDeLimites('banca', ''), 'grupos');
  assert.equal(nivelInicialDeLimites('grupo', null), 'agencias');
  assert.equal(nivelInicialDeLimites('agencia', undefined), 'taquillas');
});

test('etiquetaDeNivel: el origen heredado nombra el nivel real del ancestro', () => {
  assert.equal(etiquetaDeNivel('banca'), 'Banca');
  assert.equal(etiquetaDeNivel('grupo'), 'Grupo');
  assert.equal(etiquetaDeNivel('agencia'), 'Agencia');
  assert.equal(etiquetaDeNivel('taquilla'), 'Taquilla');
  assert.equal(etiquetaDeNivel('master'), 'Master');
  assert.equal(etiquetaDeNivel('super_master'), 'Super Master');
});

test('etiquetaDeNivel: un nivel desconocido no se muestra como taquilla', () => {
  assert.equal(etiquetaDeNivel('desconocido'), 'nivel superior');
  assert.equal(etiquetaDeNivel(null), 'nivel superior');
  assert.equal(etiquetaDeNivel(undefined), 'nivel superior');
});

test('agregarMatrizDeAlcance: valor común cuando todas las entidades coinciden', () => {
  const agregada = agregarMatrizDeAlcance({
    juegos: [{ id: 7 }],
    entidades: [
      { id: 1, name: 'Banca Uno', tipo: 'banca' },
      { id: 2, name: 'Banca Dos', tipo: 'banca' },
    ],
    limites: {
      '1:7:bs': { id: 11, limite_minimo: 10, limite_maximo: 100, limite_tiempo: null },
      '2:7:bs': { id: 12, limite_minimo: 10, limite_maximo: 100, limite_tiempo: null },
      '1:7:usd': null,
      '2:7:usd': null,
    },
  });

  assert.deepEqual(agregada.limites['7:bs'], {
    limite_minimo: 10,
    limite_maximo: 100,
    limite_tiempo: null,
  });
  assert.equal(agregada.mixto['7:bs'], false);
  assert.equal(agregada.limites['7:usd'], null);
  assert.equal(agregada.mixto['7:usd'], false);
});

test('agregarMatrizDeAlcance: celda mixta cuando unas entidades tienen fila y otras no', () => {
  const agregada = agregarMatrizDeAlcance({
    juegos: [{ id: 7 }],
    entidades: [
      { id: 1, name: 'Banca Uno', tipo: 'banca' },
      { id: 2, name: 'Banca Dos', tipo: 'banca' },
    ],
    limites: {
      '1:7:bs': { id: 11, limite_minimo: null, limite_maximo: 100, limite_tiempo: null },
      '2:7:bs': null,
    },
  });

  assert.equal(agregada.limites['7:bs'], null);
  assert.equal(agregada.mixto['7:bs'], true);
});

test('agregarMatrizDeAlcance: celda mixta cuando los valores difieren', () => {
  const agregada = agregarMatrizDeAlcance({
    juegos: [{ id: 7 }],
    entidades: [
      { id: 1, name: 'Banca Uno', tipo: 'banca' },
      { id: 2, name: 'Banca Dos', tipo: 'banca' },
    ],
    limites: {
      '1:7:bs': { id: 11, limite_minimo: null, limite_maximo: 100, limite_tiempo: null },
      '2:7:bs': { id: 12, limite_minimo: null, limite_maximo: 250, limite_tiempo: null },
    },
  });

  assert.equal(agregada.limites['7:bs'], null);
  assert.equal(agregada.mixto['7:bs'], true);
});

test('agregarMatrizDeAlcance: celda mixta cuando solo difiere el límite de tiempo', () => {
  const agregada = agregarMatrizDeAlcance({
    juegos: [{ id: 7 }],
    entidades: [
      { id: 1, name: 'Banca Uno', tipo: 'banca' },
      { id: 2, name: 'Banca Dos', tipo: 'banca' },
    ],
    limites: {
      '1:7:bs': { id: 11, limite_minimo: 10, limite_maximo: 100, limite_tiempo: 30 },
      '2:7:bs': { id: 12, limite_minimo: 10, limite_maximo: 100, limite_tiempo: 60 },
    },
  });

  assert.equal(agregada.limites['7:bs'], null, 'un valor común mentiría sobre el tiempo');
  assert.equal(agregada.mixto['7:bs'], true);
});

test('agregarMatrizDeAlcance: celda mixta cuando solo difiere el límite mínimo', () => {
  const agregada = agregarMatrizDeAlcance({
    juegos: [{ id: 7 }],
    entidades: [
      { id: 1, name: 'Banca Uno', tipo: 'banca' },
      { id: 2, name: 'Banca Dos', tipo: 'banca' },
    ],
    limites: {
      '1:7:usd': { id: 11, limite_minimo: 5, limite_maximo: 100, limite_tiempo: null },
      '2:7:usd': { id: 12, limite_minimo: 8, limite_maximo: 100, limite_tiempo: null },
    },
  });

  assert.equal(agregada.limites['7:usd'], null);
  assert.equal(agregada.mixto['7:usd'], true);
});

test('agregarMatrizDeAlcance: una sola entidad muestra su valor sin marcarla mixta', () => {
  const agregada = agregarMatrizDeAlcance({
    juegos: [{ id: 7 }],
    entidades: [{ id: 3, name: 'Agencia Tres', tipo: 'agencia' }],
    limites: {
      '3:7:bs': { id: 21, limite_minimo: null, limite_maximo: 400, limite_tiempo: null },
    },
  });

  assert.deepEqual(agregada.limites['7:bs'], {
    limite_minimo: null,
    limite_maximo: 400,
    limite_tiempo: null,
  });
  assert.equal(agregada.mixto['7:bs'], false);
  assert.equal(agregada.limites['7:usd'], null);
  assert.equal(agregada.mixto['7:usd'], false);
});

test('agregarMatrizDeAlcance: una clave ausente equivale a una fila sin valor', () => {
  const agregada = agregarMatrizDeAlcance({
    juegos: [{ id: 7 }],
    entidades: [
      { id: 1, name: 'Banca Uno', tipo: 'banca' },
      { id: 2, name: 'Banca Dos', tipo: 'banca' },
    ],
    limites: {
      '1:7:bs': { id: 11, limite_minimo: null, limite_maximo: 100, limite_tiempo: null },
    },
  });

  assert.equal(agregada.limites['7:bs'], null);
  assert.equal(agregada.mixto['7:bs'], true);
});

test('agregarMatrizDeAlcance: alcance sin entidades deja la matriz vacía y sin mixtos', () => {
  const agregada = agregarMatrizDeAlcance({
    juegos: [{ id: 7 }],
    entidades: [],
    limites: {},
  });

  assert.equal(agregada.limites['7:bs'], null);
  assert.equal(agregada.limites['7:usd'], null);
  assert.equal(agregada.mixto['7:bs'], false);
  assert.equal(agregada.mixto['7:usd'], false);
});

test('construirCuerpoMasivo: el alcance va en scope y los ítems pierden toda clave de entidad', () => {
  const items = [
    {
      juego_id: 7,
      moneda: 'bs',
      limite_maximo: 100,
      entidad_tipo: 'banca',
      entidad_id: 3,
      banca_id: 3,
      grupo_id: 4,
      agencia_id: 5,
      taquilla_id: 6,
    },
    {
      juego_id: 7,
      moneda: 'usd',
      limite_minimo: 5,
      entidad_tipo: 'grupo',
      entidad_id: 9,
    },
  ];

  const cuerpo = construirCuerpoMasivo('grupos', items);

  assert.deepEqual(cuerpo, {
    scope: { tipo: 'grupos' },
    limites: [
      { juego_id: 7, moneda: 'bs', limite_maximo: 100 },
      { juego_id: 7, moneda: 'usd', limite_minimo: 5 },
    ],
  });

  for (const item of cuerpo.limites) {
    for (const clave of ['entidad_tipo', 'entidad_id', 'banca_id', 'grupo_id', 'agencia_id', 'taquilla_id']) {
      assert.equal(clave in item, false, `el ítem masivo no puede llevar ${clave}`);
    }
  }
});

test('construirCuerpoMasivo: no muta los ítems recibidos', () => {
  const items = [{ juego_id: 7, moneda: 'bs', limite_maximo: 100, entidad_id: 3 }];

  construirCuerpoMasivo('bancas', items);

  assert.deepEqual(items, [{ juego_id: 7, moneda: 'bs', limite_maximo: 100, entidad_id: 3 }]);
});

test('construirCuerpoDeEntidad: cada ítem apunta a la entidad y no se envía scope', () => {
  const items = [{ juego_id: 7, moneda: 'bs', limite_maximo: 100 }];

  const cuerpo = construirCuerpoDeEntidad('agencia', 42, items);

  assert.deepEqual(cuerpo, {
    limites: [{ juego_id: 7, moneda: 'bs', limite_maximo: 100, entidad_tipo: 'agencia', entidad_id: 42 }],
  });
  assert.equal('scope' in cuerpo, false);
});

test('construirCuerpoDeEntidad: la entidad del ítem se reemplaza por la entidad elegida', () => {
  const cuerpo = construirCuerpoDeEntidad('taquilla', 9, [
    { juego_id: 7, moneda: 'bs', limite_maximo: 100, entidad_tipo: 'banca', entidad_id: 1, banca_id: 1 },
  ]);

  assert.deepEqual(cuerpo.limites[0], {
    juego_id: 7,
    moneda: 'bs',
    limite_maximo: 100,
    banca_id: 1,
    entidad_tipo: 'taquilla',
    entidad_id: 9,
  });
});

test('construirCuerpoDeEntidad: no muta los ítems recibidos', () => {
  const items = [{ juego_id: 7, moneda: 'bs', limite_maximo: 100 }];

  construirCuerpoDeEntidad('taquilla', 9, items);

  assert.deepEqual(items, [{ juego_id: 7, moneda: 'bs', limite_maximo: 100 }]);
});

test('impactoDeGuardadoMasivo: declara a cuántas entidades y con cuántas celdas se escribe', () => {
  assert.deepEqual(
    impactoDeGuardadoMasivo(12, [
      { juego_id: 7, moneda: 'bs' },
      { juego_id: 7, moneda: 'usd' },
      { juego_id: 8, moneda: 'bs' },
    ]),
    { entidades: 12, celdas: 3 },
  );
});

test('impactoDeGuardadoMasivo: un alcance sin entidades declara cero', () => {
  assert.deepEqual(impactoDeGuardadoMasivo(0, [{ juego_id: 7, moneda: 'bs' }]), {
    entidades: 0,
    celdas: 1,
  });
});

test('celdasMixtasTocadas: lista las celdas mixtas que el guardado va a sobrescribir', () => {
  const items = [
    { juego_id: 7, moneda: 'bs', limite_maximo: 100 },
    { juego_id: 7, moneda: 'usd', limite_maximo: 50 },
    { juego_id: 8, moneda: 'bs', limite_maximo: 10 },
  ];
  const mixto = { '7:bs': true, '7:usd': false, '8:bs': true };

  assert.deepEqual(celdasMixtasTocadas(items, mixto), ['7:bs', '8:bs']);
});

test('celdasMixtasTocadas: sin celdas mixtas no hay nada que confirmar', () => {
  assert.deepEqual(celdasMixtasTocadas([{ juego_id: 7, moneda: 'bs' }], { '7:bs': false }), []);
});

test('motivoCompleto: el guardado masivo no procede sin código de motivo', () => {
  assert.equal(motivoCompleto({ reason_code: 'business_decision', reason_text: '' }), true);
  assert.equal(motivoCompleto({ reason_code: '', reason_text: 'algo' }), false);
  assert.equal(motivoCompleto({ reason_code: '   ', reason_text: null }), false);
  assert.equal(motivoCompleto(null), false);
  assert.equal(motivoCompleto(undefined), false);
});

test('rotuloMasivoDeNivel: cada nivel usa el artículo que concuerda con su género', () => {
  assert.equal(rotuloMasivoDeNivel('masters'), 'Todos los masters');
  assert.equal(rotuloMasivoDeNivel('grupos'), 'Todos los grupos');
  assert.equal(rotuloMasivoDeNivel('bancas'), 'Todas las bancas');
  assert.equal(rotuloMasivoDeNivel('agencias'), 'Todas las agencias');
  assert.equal(rotuloMasivoDeNivel('taquillas'), 'Todas las taquillas');
});

test('rotuloMasivoDeNivel: ningún nivel del catálogo queda con el género cambiado', () => {
  const MASCULINOS: NivelAlcance[] = ['masters', 'grupos'];
  const FEMENINOS: NivelAlcance[] = ['bancas', 'agencias', 'taquillas'];

  for (const nivel of nivelesConGuardadoMasivo()) {
    const rotulo = rotuloMasivoDeNivel(nivel);
    const esMasculino = MASCULINOS.includes(nivel);

    assert.equal(
      rotulo.startsWith(esMasculino ? 'Todos los ' : 'Todas las '),
      true,
      `el nivel ${nivel} debe rotularse como ${esMasculino ? 'Todos los' : 'Todas las'}: ${rotulo}`,
    );
    assert.equal(rotulo.endsWith(nivel), true, `el rótulo de ${nivel} debe nombrarlo: ${rotulo}`);
    assert.equal(rotulo.includes('  '), false, `el rótulo de ${nivel} no puede llevar doble espacio`);
  }

  assert.deepEqual(
    [...MASCULINOS, ...FEMENINOS].sort(),
    [...nivelesConGuardadoMasivo()].sort(),
    'el catálogo de niveles masivos no puede crecer sin que esta prueba lo cubra',
  );
});

test('rotuloMasivoDeNivel: un nivel fuera del catálogo no inventa un género', () => {
  for (const nivel of ['consorcio', '', null, undefined]) {
    assert.equal(
      rotuloMasivoDeNivel(nivel),
      'Todas las entidades',
      `el nivel ${String(nivel)} no está en el catálogo: ${rotuloMasivoDeNivel(nivel)}`,
    );
  }
});

test('limites.astro: la opción de guardado masivo sale del helper, no de un artículo fijo', () => {
  const fuente = readFileSync(new URL('../pages/limites.astro', import.meta.url), 'utf8');

  assert.ok(
    fuente.includes('rotuloMasivoDeNivel'),
    'la página de límites debe usar el helper de rótulo masivo',
  );
  assert.equal(
    /Todas las \$\{/.test(fuente),
    false,
    'la página no puede seguir componiendo el rótulo con un artículo fijo',
  );
});
