import test from 'node:test';
import assert from 'node:assert/strict';

import { alcanceCoincide, crearCargaDeAlcance } from './limites-carga.ts';

interface RespuestaDiferida<T> {
  promesa: Promise<T>;
  resolver: (valor: T) => void;
}

function diferida<T>(): RespuestaDiferida<T> {
  let resolver: (valor: T) => void = () => {};
  const promesa = new Promise<T>((cumplir) => {
    resolver = cumplir;
  });

  return { promesa, resolver };
}

test('crearCargaDeAlcance: la carga vigente aplica sus datos', async () => {
  const carga = crearCargaDeAlcance();
  const aplicados: string[] = [];

  const aplicada = await carga.cargar(async () => 'bancas', (datos) => aplicados.push(datos));

  assert.equal(aplicada, true);
  assert.deepEqual(aplicados, ['bancas']);
});

test('crearCargaDeAlcance: una respuesta que llega fuera de orden se descarta', async () => {
  const carga = crearCargaDeAlcance();
  const aplicados: string[] = [];
  const respuestaVieja = diferida<string>();
  const respuestaNueva = diferida<string>();

  const corridaVieja = carga.cargar(() => respuestaVieja.promesa, (datos) => aplicados.push(datos));
  const corridaNueva = carga.cargar(() => respuestaNueva.promesa, (datos) => aplicados.push(datos));

  // La respuesta del nivel nuevo llega primero y la del nivel viejo después.
  respuestaNueva.resolver('grupos');
  assert.equal(await corridaNueva, true);

  respuestaVieja.resolver('bancas');
  assert.equal(await corridaVieja, false);

  assert.deepEqual(aplicados, ['grupos'], 'la matriz mostrada nunca puede quedar con el nivel viejo');
});

test('crearCargaDeAlcance: invalidar descarta la corrida en vuelo', async () => {
  const carga = crearCargaDeAlcance();
  const aplicados: string[] = [];
  const respuesta = diferida<string>();

  const corrida = carga.cargar(() => respuesta.promesa, (datos) => aplicados.push(datos));

  carga.invalidar();
  respuesta.resolver('taquillas');

  assert.equal(await corrida, false);
  assert.deepEqual(aplicados, []);
});

test('crearCargaDeAlcance: el error de la carga vigente se informa una sola vez', async () => {
  const carga = crearCargaDeAlcance();
  const errores: string[] = [];

  const aplicada = await carga.cargar(
    async () => {
      throw new Error('sin permiso');
    },
    () => {},
    (error) => errores.push((error as Error).message),
  );

  assert.equal(aplicada, false);
  assert.deepEqual(errores, ['sin permiso']);
});

test('crearCargaDeAlcance: el error de una carga superada no se muestra', async () => {
  const carga = crearCargaDeAlcance();
  const errores: string[] = [];
  const aplicada = diferida<string>();

  const corridaVieja = carga.cargar(
    () => aplicada.promesa,
    () => {},
    (error) => errores.push((error as Error).message),
  );

  // Otra selección arranca una carga nueva antes de que la vieja responda.
  carga.invalidar();
  aplicada.resolver('bancas');

  assert.equal(await corridaVieja, false);
  assert.deepEqual(errores, []);
});

test('crearCargaDeAlcance: la última carga iniciada gana aunque la anterior resuelva después', async () => {
  const carga = crearCargaDeAlcance();
  const aplicados: string[] = [];
  const primera = diferida<string>();
  const segunda = diferida<string>();
  const tercera = diferida<string>();

  const corridas = [
    carga.cargar(() => primera.promesa, (datos) => aplicados.push(datos)),
    carga.cargar(() => segunda.promesa, (datos) => aplicados.push(datos)),
    carga.cargar(() => tercera.promesa, (datos) => aplicados.push(datos)),
  ];

  tercera.resolver('agencias');
  primera.resolver('bancas');
  segunda.resolver('grupos');

  assert.deepEqual(await Promise.all(corridas), [false, false, true]);
  assert.deepEqual(aplicados, ['agencias']);
});

test('alcanceCoincide: solo coincide cuando nivel y entidad son los mismos', () => {
  const actual = { nivel: 'grupos', entidad: '' };

  assert.equal(alcanceCoincide({ nivel: 'grupos', entidad: '' }, actual), true);
  assert.equal(alcanceCoincide({ nivel: 'bancas', entidad: '' }, actual), false);
  assert.equal(alcanceCoincide({ nivel: 'grupos', entidad: '7' }, actual), false);
  assert.equal(alcanceCoincide(null, actual), false);
  assert.equal(alcanceCoincide(undefined, actual), false);
});
