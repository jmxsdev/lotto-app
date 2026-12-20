import { readdirSync, readFileSync } from 'node:fs';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';

/**
 * Guarda contra pruebas focalizadas: un `.only` deja el resto de la suite sin
 * ejecutar y el CI en verde con cobertura de mentira. Falla antes de correr
 * los tests para que la corrida sea siempre completa.
 */

const raiz = fileURLToPath(new URL('..', import.meta.url));
const patron = /\b(?:test|it|describe|suite)\.only\b/;

function pruebasDe(directorio) {
  const encontrados = [];

  for (const entrada of readdirSync(directorio, { withFileTypes: true })) {
    const ruta = join(directorio, entrada.name);

    if (entrada.isDirectory()) {
      encontrados.push(...pruebasDe(ruta));
      continue;
    }

    if (entrada.name.endsWith('.test.ts') || entrada.name.endsWith('.test.mts')) {
      encontrados.push(ruta);
    }
  }

  return encontrados;
}

const marcados = [];

for (const archivo of pruebasDe(join(raiz, 'src'))) {
  readFileSync(archivo, 'utf8')
    .split('\n')
    .forEach((linea, indice) => {
      if (patron.test(linea)) {
        marcados.push(`${archivo}:${indice + 1}: ${linea.trim()}`);
      }
    });
}

if (marcados.length > 0) {
  console.error('Hay pruebas focalizadas (.only): el resto de la suite quedaría sin ejecutar.');
  for (const marcado of marcados) {
    console.error(`  ${marcado}`);
  }
  process.exit(1);
}

console.log('Sin pruebas focalizadas: la suite corre completa.');
