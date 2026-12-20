/**
 * Utilidad compartida para la tabla configurable de límites (juego × moneda).
 *
 * Modos:
 * - 'entidad': matriz de UNA entidad (banca/grupo/taquilla) con origen heredado.
 * - 'scope': matriz general de un tipo (todas las bancas/grupos/agencias) con
 *   indicador mixto y guardado masivo por alcance.
 *
 * Semántica de guardado (present-fields-only): solo se envían las celdas que
 * el usuario modificó. Una celda vacía = no tocar. El panel nunca envía nulls
 * (limpiar/heredar se hace por DELETE por fila).
 *
 * Con `filaDeTodosLosJuegos` la tabla agrega arriba de todo una fila especial
 * "Todos los juegos" (una fila por moneda, con los mismos campos editables que
 * las filas normales). Lo que se escriba ahí se aplica al guardar a todos los
 * juegos cargados: cada destino recibe solo los campos que su tipo declara y
 * la fila gana sobre las ediciones individuales en los campos que trae con
 * valor. La fila es la primera del cuerpo y se ve en cualquier página.
 */

import { icono } from './iconos.ts';
import { showModal } from './modal.ts';
import { openReasonModal, type ReasonPayload } from './reason-modal.ts';
import { etiquetaDeNivel } from './limites-alcance.ts';
import {
  columnasDeLimites,
  type CampoLimiteEsquema,
  type ColumnaLimite,
} from './limites-esquema.ts';
import {
  construirPlanDeMasivoPorJuegos,
  fusionarItemsDeGuardado,
  type CeldaDeConfiguracion,
  type PlanDeMasivoPorJuegos,
} from './limites-masivo-juegos.ts';

export type { CampoLimiteEsquema };

export interface DatosTablaLimites {
  juegos: {
    id: number;
    name: string;
    slug: string;
    type: string;
    tipo?: { limites_schema?: CampoLimiteEsquema[] | null } | null;
  }[];
  limites: Record<string, any | null>; // "juego:moneda" (entidad) | "entidad:juego:moneda" (scope)
  origen?: Record<string, any | null> | null; // solo modo entidad
  entidades?: { id: number; name: string; tipo: string }[]; // solo modo scope
  mixto?: Record<string, boolean> | null; // solo modo scope
}

export interface OpcionesTablaLimites {
  modo: 'entidad' | 'scope';
  tipoEntidad?: 'banca' | 'grupo' | 'taquilla';
  entidadId?: number;
  alcance?: { tipo: 'banca' | 'grupo' | 'taquilla'; id: number } | null;
  mostrarOrigen?: boolean;
  filasPorPagina?: number;
  puedeEditar?: boolean;                    // default true; false => inputs disabled y sin columna Acciones
  filaDeTodosLosJuegos?: boolean;           // default false; true => fila especial "Todos los juegos" arriba de la tabla
  eliminar?: (id: number, reason: ReasonPayload) => Promise<any>;  // ausente => sin botón Limpiar (create mode y modo scope)
  cargarDatos: () => Promise<DatosTablaLimites>;
  guardar: (payload: {
    scope?: { tipo: string; id: number } | null;
    limites: Record<string, any>[];
  }) => Promise<any>;
}

interface Linea {
  juegoId: number;
  juegoName: string;
  juegoType: string;
  moneda: 'bs' | 'usd';
  clave: string; // clave del mapa de límites
  valor: any | null;
  origen: any | null;
  mixto: boolean;
}

// La participación ya no es una columna de límites: vive en el módulo de
// participaciones y se edita en “Mi entidad > Participación”. Las columnas
// restantes salen del `limites_schema` del tipo de juego; si el catálogo aún
// no define schema, se mantiene la matriz mínima histórica (ver
// `limites-esquema.ts`, que es la única fuente de esa regla).

const MONEDAS = ['bs', 'usd'] as const;

export function crearTablaLimites(opts: OpcionesTablaLimites) {
  const filasPorPagina = opts.filasPorPagina ?? 15;
  const puedeEditar = opts.puedeEditar ?? true;
  const mostrarAcciones = opts.modo === 'entidad' && puedeEditar && !!opts.eliminar;
  const conFilaDeTodosLosJuegos = opts.filaDeTodosLosJuegos === true;
  let datos: DatosTablaLimites = { juegos: [], limites: {} };
  let lineas: Linea[] = [];
  let pagina = 0;
  let busqueda = '';
  const tocadas = new Map<string, Record<string, any>>(); // clave -> {campo: valor}
  // Fila especial "Todos los juegos": moneda -> {campo: valor}. Solo lo que el
  // operador escribe ahí; arranca vacía porque vacío = no tocar.
  const filaDeTodosLosJuegos = new Map<string, Record<string, any>>();
  let el: HTMLElement | null = null;

  function construirLineas(): Linea[] {
    const lineasTmp: Linea[] = [];
    for (const juego of datos.juegos) {
      for (const moneda of MONEDAS) {
        const clave = opts.modo === 'scope' && opts.alcance?.id
          ? `${opts.alcance.id}:${juego.id}:${moneda}`
          : `${juego.id}:${moneda}`;
        lineasTmp.push({
          juegoId: juego.id,
          juegoName: juego.name,
          juegoType: juego.type ?? '',
          moneda,
          clave,
          valor: datos.limites[clave] ?? null,
          origen: datos.origen?.[clave] ?? null,
          mixto: opts.modo === 'scope' ? (datos.mixto?.[`${juego.id}:${moneda}`] ?? false) : false,
        });
      }
    }
    return lineasTmp;
  }

  function lineasFiltradas(): Linea[] {
    const q = busqueda.trim().toLowerCase();
    if (!q) return lineas;
    return lineas.filter((l) => l.juegoName.toLowerCase().includes(q));
  }

  function totalPaginas(): number {
    return Math.max(1, Math.ceil(lineasFiltradas().length / filasPorPagina));
  }

  function valorInicial(linea: Linea, campo: string): any {
    const tocada = tocadas.get(linea.clave);
    if (tocada && campo in tocada) return tocada[campo];
    return linea.valor?.[campo] ?? '';
  }

  /**
   * Registra el valor tipeado en un input de la tabla. Vacío borra el campo:
   * la celda vacía no viaja al guardado.
   */
  function registrarValor(
    mapa: Map<string, Record<string, any>>,
    clave: string,
    campo: string,
    tipo: string | undefined,
    valor: string,
  ) {
    if (!mapa.has(clave)) mapa.set(clave, {});
    const entrada = mapa.get(clave)!;
    if (valor === '') {
      delete entrada[campo];
      return;
    }
    const numero = tipo === 'integer' ? parseInt(valor, 10) : parseFloat(valor);
    entrada[campo] = Number.isNaN(numero) ? valor : numero;
  }

  function camposDeLaFilaDeTodosLosJuegos(moneda: string): Record<string, any> {
    return filaDeTodosLosJuegos.get(moneda) ?? {};
  }

  function hayValoresEnLaFilaDeTodosLosJuegos(): boolean {
    for (const campos of filaDeTodosLosJuegos.values()) {
      if (Object.keys(campos).length > 0) return true;
    }
    return false;
  }

  function celdasDeLaFilaDeTodosLosJuegos(): CeldaDeConfiguracion[] {
    return MONEDAS.map((moneda) => ({
      moneda,
      campos: { ...camposDeLaFilaDeTodosLosJuegos(moneda) },
    }));
  }

  function pintarPaginacion(arriba: boolean): string {
    const total = totalPaginas();
    const btn = (p: number, label: string, disabled = false) =>
      `<button class="pag-btn" data-pag="${p}" ${disabled ? 'disabled' : ''}>${label}</button>`;
    let nums = '';
    for (let p = 1; p <= total; p++) {
      nums += `<button class="pag-btn ${p === pagina + 1 ? 'pag-activa' : ''}" data-pag="${p}">${p}</button>`;
    }
    const cls = arriba ? 'pag-top' : 'pag-bottom';
    return `<div class="${cls} pag-wrap">${btn(pagina, `<span aria-hidden="true">${icono('chevron-left')}</span> Anterior`, pagina === 0)}${nums}${btn(pagina + 2, `Siguiente <span aria-hidden="true">${icono('chevron-right')}</span>`, pagina + 1 >= total)}</div>`;
  }

  /**
   * Fila especial "Todos los juegos": primera del cuerpo, una fila por moneda
   * y con los mismos campos editables que las filas de juego. Nunca se filtra
   * por la búsqueda ni entra en la paginación: se ve en cualquier página.
   */
  function pintarFilaDeTodosLosJuegos(columnas: ColumnaLimite[]): string {
    const deshabilitado = !puedeEditar ? 'disabled' : '';
    let html = '';

    MONEDAS.forEach((moneda, indice) => {
      const badge = moneda === 'bs'
        ? '<span class="moneda-badge moneda-bs">BS</span>'
        : '<span class="moneda-badge moneda-usd">USD</span>';
      const celdaDeTitulo = indice === 0
        ? `<td rowspan="2" class="todos-los-juegos-celda">`
          + `<strong class="todos-los-juegos-titulo">Todos los juegos</strong>`
          + `<span class="todos-los-juegos-nota">Se aplica a todos los juegos al guardar.</span>`
          + (puedeEditar ? '<button class="limpiar-fila-todos-btn" type="button">Limpiar</button>' : '')
          + `</td>`
        : '';

      html += `<tr class="fila-todos-los-juegos">${celdaDeTitulo}<td>${badge}</td>`;

      for (const c of columnas) {
        const valor = camposDeLaFilaDeTodosLosJuegos(moneda)[c.campo] ?? '';
        const step = c.tipo === 'integer' ? '1' : '0.01';
        html += `<td><input type="number" step="${step}" min="0" data-fila-todos="1" data-moneda="${moneda}" data-campo="${c.campo}" data-tipo="${c.tipo}" value="${valor}" ${deshabilitado}></td>`;
      }

      if (opts.mostrarOrigen) html += '<td></td>';
      if (mostrarAcciones) html += '<td></td>';
      html += '</tr>';
    });

    return html;
  }

  function pintarTabla(): string {
    const filtradas = lineasFiltradas();
    const inicio = pagina * filasPorPagina;
    const visibles = filtradas.slice(inicio, inicio + filasPorPagina);
    const columnas = columnasDeLimites(datos.juegos);
    // Sin juegos cargados la fila especial no tiene destino: no se pinta.
    const conFilaEspecial = conFilaDeTodosLosJuegos && datos.juegos.length > 0;

    if (visibles.length === 0 && !conFilaEspecial) {
      return '<div class="loading">No hay juegos para mostrar.</div>';
    }

    let html = pintarPaginacion(true);
    html += `<div class="table-wrap"><table><thead><tr><th>Juego</th><th>Moneda</th>`;
    for (const c of columnas) html += `<th>${c.etiqueta}</th>`;
    if (opts.mostrarOrigen) html += '<th>Origen</th>';
    if (mostrarAcciones) html += '<th>Acciones</th>';
    html += '</tr></thead><tbody>';

    if (conFilaEspecial) html += pintarFilaDeTodosLosJuegos(columnas);

    if (visibles.length === 0) {
      const columnasTotales = 2 + columnas.length + (opts.mostrarOrigen ? 1 : 0) + (mostrarAcciones ? 1 : 0);
      html += `<tr><td colspan="${columnasTotales}">No hay juegos para mostrar.</td></tr>`;
    }

    let juegoActual = 0;
    for (const linea of visibles) {
      const esNuevoJuego = linea.juegoId !== juegoActual;
      juegoActual = linea.juegoId;
      const nombreJuego = esNuevoJuego
        ? `<td rowspan="2"><strong>${linea.juegoName}</strong></td>`
        : '';
      const badge = linea.moneda === 'bs'
        ? '<span class="moneda-badge moneda-bs">BS</span>'
        : '<span class="moneda-badge moneda-usd">USD</span>';

      html += `<tr>${nombreJuego}<td>${badge}</td>`;

      for (const c of columnas) {
        const inicial = valorInicial(linea, c.campo);
        const mixto = linea.mixto && !(linea.clave in tocadas);
        const ph = mixto ? 'placeholder="mixto"' : '';
        const disabled = !puedeEditar ? 'disabled' : '';
        const step = c.tipo === 'integer' ? '1' : '0.01';
        html += `<td><input type="number" step="${step}" min="0" data-clave="${linea.clave}" data-campo="${c.campo}" data-tipo="${c.tipo}" value="${inicial}" ${ph} ${disabled}></td>`;
      }

      if (opts.mostrarOrigen) {
        const origen = linea.origen;
        const txt = origen
          ? `<span class="origen-tag">hereda de ${etiquetaDeNivel(origen.nivel)}: ${origen.valor ? Object.values(origen.valor)[0] : 'valor'}</span>`
          : '';
        html += `<td>${txt}</td>`;
      }

      if (mostrarAcciones) {
        // Limpiar solo en filas propias (con id): las celdas heredadas vuelven
        // a heredar del nivel superior vía DELETE (decisión A6 del design).
        const boton = linea.valor?.id
          ? `<button class="limpiar-btn" data-id="${linea.valor.id}" data-clave="${linea.clave}" type="button">Limpiar</button>`
          : '';
        html += `<td>${boton}</td>`;
      }

      html += '</tr>';
    }

    html += '</tbody></table></div>';
    html += pintarPaginacion(false);
    return html;
  }

  function montar(contenedor: HTMLElement) {
    el = contenedor;
    contenedor.innerHTML = '<div class="loading">Cargando límites...</div>';
    opts.cargarDatos()
      .then((d) => {
        datos = d;
        lineas = construirLineas();
        pintar();
      })
      .catch((e) => {
        contenedor.innerHTML = '<div class="loading">Error: ' + e.message + '</div>';
      });
  }

  function pintar() {
    if (!el) return;
    el.innerHTML = pintarTabla();
    el.querySelectorAll<HTMLButtonElement>('.pag-btn').forEach((btn) => {
      btn.addEventListener('click', () => {
        pagina = parseInt(btn.dataset.pag || '1', 10) - 1;
        pintar();
      });
    });
    el.querySelectorAll<HTMLInputElement>('input[data-clave]').forEach((input) => {
      input.addEventListener('input', () => {
        registrarValor(
          tocadas,
          input.dataset.clave!,
          input.dataset.campo!,
          input.dataset.tipo,
          input.value,
        );
      });
    });
    el.querySelectorAll<HTMLInputElement>('input[data-fila-todos]').forEach((input) => {
      input.addEventListener('input', () => {
        registrarValor(
          filaDeTodosLosJuegos,
          input.dataset.moneda!,
          input.dataset.campo!,
          input.dataset.tipo,
          input.value,
        );
      });
    });
    el.querySelectorAll<HTMLButtonElement>('.limpiar-fila-todos-btn').forEach((btn) => {
      btn.addEventListener('click', () => {
        // Solo vacía los inputs de la fila especial: no toca ninguna celda de
        // juego ni borra límites guardados.
        filaDeTodosLosJuegos.clear();
        pintar();
      });
    });
    el.querySelectorAll<HTMLButtonElement>('.limpiar-btn').forEach((btn) => {
      btn.addEventListener('click', async () => {
        const id = parseInt(btn.dataset.id || '0', 10);
        const clave = btn.dataset.clave!;
        const ok = await showModal({
          message: '¿Eliminar este límite? La celda volverá a heredar del nivel superior.',
          type: 'confirm',
        });
        if (!ok) return;
        const reason = await openReasonModal({
          title: 'Eliminar límite',
          action: 'game.limit_deleted',
          required: true,
        });
        if (!reason) return;
        try {
          await opts.eliminar!(id, reason);
          // Fila borrada: descartar ediciones pendientes y recalcular el origen heredado
          tocadas.delete(clave);
          datos = await opts.cargarDatos();
          lineas = construirLineas();
          pintar();
        } catch (err) {
          await showModal({ message: err.message, type: 'error' });
          // Carrera 404 (fila ya borrada en otro lugar): refrescar sin tocar tocadas
          if ((err as any)?.status === 404) {
            datos = await opts.cargarDatos();
            lineas = construirLineas();
            pintar();
          }
        }
      });
    });
  }

  function buscar(texto: string) {
    busqueda = texto;
    pagina = 0;
    pintar();
  }

  function construirItems(): Record<string, any>[] {
    // Construir ítems solo con campos tocados (present-fields-only)
    const limites: Record<string, any>[] = [];
    for (const [clave, campos] of tocadas) {
      const [juegoId, moneda] = clave.split(':').slice(-2) as [string, string];
      const item: Record<string, any> = {
        juego_id: parseInt(juegoId, 10),
        moneda,
        ...campos,
      };
      limites.push(item);
    }
    return limites;
  }

  /** Ítems modificados (sin enviarlos). Útil para persistir límites junto a la creación de la entidad. */
  function itemsTocados(): Record<string, any>[] {
    return construirItems();
  }

  /**
   * Plan de la fila especial "Todos los juegos": qué se escribiría en cada
   * juego cargado con lo que hay tipeado en esa fila. Solo viajan los campos
   * con valor y cada destino recibe los que su tipo declara.
   */
  function planDeTodosLosJuegos(): PlanDeMasivoPorJuegos {
    if (!conFilaDeTodosLosJuegos) {
      return { items: [], juegosDestino: [], juegosSinEscritura: [], celdas: 0, camposOmitidos: 0 };
    }

    return construirPlanDeMasivoPorJuegos({
      juegos: datos.juegos,
      celdasDeOrigen: celdasDeLaFilaDeTodosLosJuegos(),
    });
  }

  /** ¿Hay algo escrito en la fila especial? */
  function filaDeTodosLosJuegosConValores(): boolean {
    return conFilaDeTodosLosJuegos && hayValoresEnLaFilaDeTodosLosJuegos();
  }

  /** Ítems que viajan al guardado: fila especial fusionada con las ediciones individuales. */
  function itemsDeGuardado(): Record<string, any>[] {
    return fusionarItemsDeGuardado({
      itemsDeTodosLosJuegos: planDeTodosLosJuegos().items,
      itemsEditados: construirItems(),
    });
  }

  async function guardar(): Promise<any> {
    const limites = itemsDeGuardado();
    if (limites.length === 0) {
      throw new Error('No hay cambios para guardar.');
    }
    const payload: any = { limites };
    if (opts.modo === 'scope' && opts.alcance) {
      payload.scope = opts.alcance;
    }
    const resultado = await opts.guardar(payload);
    tocadas.clear();
    filaDeTodosLosJuegos.clear();
    return resultado;
  }

  function hayCambios(): boolean {
    return tocadas.size > 0 || filaDeTodosLosJuegosConValores();
  }

  return {
    montar,
    pintar,
    buscar,
    guardar,
    hayCambios,
    itemsTocados,
    itemsDeGuardado,
    planDeTodosLosJuegos,
    filaDeTodosLosJuegosConValores,
  };
}
