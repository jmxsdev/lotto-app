# Diseño — Participación de ganancias

**Estado:** implementado en F3b-10a/10b/10c y F3b-11 (2026-12-09).

> **Actualización 2026-12-09:** el modelo vigente es la sección
> “Modelo 2026-12-09 — participación por juego; retiro de tasas/comisiones” al
> final. Las secciones 1–8 quedan como histórico; el modelo de tasas/comisiones
> se retira.
**Objetivo:** módulo de kernel para asignar y distribuir la participación de
ganancias en el árbol, sin depender de cómo cada sistema calcula las ganancias.

## 1. Concepto

La participación es la **riqueza que un padre asigna a sus hijos** sobre las
ganancias. El nodo raíz es el `super_master`, que nace con el **100%** de la
participación. Cada padre puede asignar parte de su porcentaje a sus hijos
directos; lo que no asigna queda como **retenido** por el padre.

Reglas:

- **Suma cero:** un padre no puede asignar a sus hijos más de lo que tiene.
- Si asigna todo, su retenido queda en 0.
- Un hijo puede asignar a su vez parte de lo que recibió a sus hijos.
- La suma de todos los retenidos y asignaciones hoja es siempre 100%.
- No se asignan porcentajes negativos.
- Un padre solo asigna a sus **hijos directos**; no salta niveles.
- El porcentaje es una propiedad del hijo, validada contra el padre actual.
- No se guarda un `parent_id` de configuración: la relación se resuelve por el
  árbol actual. Si un hijo se mueve de padre, su porcentaje se revalida contra
  el nuevo padre.

## 2. Ejemplo

```text
super_master: 100% (10,000 bps)
  asigna 10% a master M1; retiene 90%
  asigna 20% a master M2; retiene 70%

M1 (10%):
  asigna 5% a banca B1
  asigna 3% a banca B2
  retiene 2%

B1 (5%):
  asigna 2% a grupo G1
  retiene 3%

Distribución final:
  super_master 70%
  M2           20%
  M1            2%
  B2            3%
  B1            3%
  G1            2%
  Total       100%
```

Si la ganancia del período es 1,000,000 Bs:

```text
super_master: 700,000
M2:           200,000
M1:            20,000
B2:            30,000
B1:            30,000
G1:            20,000
```

### Validaciones

- M1 intenta asignar 11% → inválido (solo tiene 10%).
- M1 asigna 6% a B1 y 5% a B2 → inválido (suma 11% > 10%).
- B1 intenta asignar 6% a G1 → inválido (solo tiene 5%).
- Si M1 baja su asignación a B1 de 5% a 4%, B1 debe ajustar a G1 si su
  asignación queda por encima de su nuevo total.

## 3. Independencia del cálculo de ganancias

El módulo **no calcula ganancias**. Solo maneja:

- porcentajes en **basis points** (1% = 100 bps; 100% = 10,000 bps);
- el árbol de asignaciones;
- la validación de suma cero;
- la distribución de un monto que recibe como input.

Dos formas de uso:

1. **Solo porcentajes:** el módulo devuelve el porcentaje efectivo de cada
   entidad; cada sistema lo aplica a su propio cálculo de ganancias.
2. **Distribución:** el sistema calcula la ganancia (como quiera) y la pasa al
   módulo; el módulo devuelve el monto por entidad.

```php
interface CalculadoraGanancias
{
    public function ganancias(Periodo $periodo): Monto;
}
```

Cada sistema implementa su `CalculadoraGanancias`; el árbol de participación es
el mismo. El kernel no conoce ingresos, costos ni reglas de negocio de ganancia.

## 4. Modelo de kernel propuesto

```text
Lotto\Kernel\Participaciones\Domain
  - Porcentaje        (basis points, 0..10000)
  - Participacion     (entidad, porcentaje, vigencia)
  - ArbolParticipacion (relación actual padre-hijo)
  - PoliticaParticipacion (asignar, validar suma cero, disponible)
  - DistribuidorGanancias (monto + árbol → montos por entidad)
  - ReglaRedondeo     (residuo por centavos)
```

Invariantes puras:

- raíz = 100%;
- `suma(hijos) ≤ asignado(padre)`;
- `retenido = asignado - suma(hijos)`;
- no negativo;
- el porcentaje de un hijo no puede superar el disponible del padre;
- el movimiento de un hijo revalida contra el nuevo padre.

## 5. Persistencia y árbol

Tabla propuesta `participaciones`:

```text
id
entidad_tipo / entidad_id     (hijo)
porcentaje_bps
vigente_desde / vigente_hasta (opcional, para historial)
created_by / updated_by
timestamps
unique(entidad_tipo, entidad_id, vigente_desde)
```

- El padre no se guarda como `parent_id` de configuración: se deriva del árbol
  actual de la entidad.
- Para auditoría histórica se puede guardar `asignado_por` (usuario) y el
  período de vigencia.
- Al distribuir ganancias de un período, se usa el porcentaje vigente en ese
  período; si no hay historial, se usa el actual.

## 6. Autorización

- El padre asigna a sus hijos directos.
- El hijo no puede asignarse a sí mismo ni al padre.
- Un ancestro puede ver el árbol completo de su subárbol.
- Cambios auditados con actor, entidad, porcentaje anterior/nuevo y motivo.
- Si un padre reduce su asignación y deja inválidos a sus descendientes, se
  aplica la misma política B de D-04 (advertencia, cascada y auditoría) o se
  rechaza el cambio.

## 7. Casos especiales

- **Entidad desactivada:** su porcentaje queda en el padre como escrow mientras
  dure la suspensión (los hijos inactivos no reciben en `DistribuidorGanancias`);
  no se puede asignar participación a un hijo inactivo (422) hasta reactivarlo.
- **Reactivación:** la asignación se conserva; al reactivar vuelve a repartirse
  si sigue cabiendo.
- **Movimiento de entidad:** implementado según §C — se **rechaza** (422 con
  `maximo_permitido_bps`) si el porcentaje no cabe en el disponible del nuevo
  padre; si cabe, se re-parenta la fila y se audita con actor/motivo.
- **Redondeo:** `DistribuidorGanancias` reparte en centavos con **largest
  remainder**; el residuo va a los mayores restos y los empates se resuelven por
  clave ascendente.
- **Dos sistemas:** comparten el árbol de participación, pero cada uno calcula
  sus ganancias y llama al distribuidor con su monto.

## 8. Preguntas abiertas (resueltas en F3b-10/11 y remediación 2026-12-15)

1. **Historial:** append-only por fila con vigencia (`participaciones`); cada
   asignación guarda `porcentaje_anterior_bps`, `reason_code`, `reason_text` y
   actor (`created_by`); la API `historial` expone actor/motivo/porcentaje
   anterior. La consulta usa la vigencia del período consultado.
2. **Entidad desactivada:** el porcentaje queda en escrow en el padre; no se
   asigna a hijos inactivos (422); la asignación se conserva al reactivar.
3. **Movimiento:** se rechaza con 422 (`maximo_permitido_bps`) si no cabe; si
   cabe, se re-parenta y audita.
4. **Redondeo:** largest remainder en centavos, empate por clave ascendente.
5. **Hijo con 0%:** no puede asignar a sus hijos (suma cero; disponible 0).
6. **Cuándo se cambia:** en cualquier momento; el período cerrado se recalcula
   con la vigencia a su fecha (`arbol(..., fechaFin)`).
7. **`juego_limites.participacion`:** **retirado** (F3b-05d y migración
   genérica R4); la participación vive solo en `participaciones`.

---

# Decisiones de diseño (2026-12-08)

**Estado:** implementado (F3b-10a/10b/10c/11) y reforzado en la remediación
F3b (2026-12-15). Las preguntas abiertas de la sección 8 quedaron resueltas.

## A. Historial y período

**Propuesta:** historial **append-only** con vigencia.

```text
participaciones
  id
  entidad_tipo / entidad_id       (hijo)
  porcentaje_bps                  (0..10000)
  vigente_desde / vigente_hasta   (vigente_hasta NULL = actual)
  created_by / updated_by
  timestamps
  unique(entidad_tipo, entidad_id, vigente_desde)
```

- Cambiar un porcentaje cierra la fila abierta (`vigente_hasta = ahora`) e
  inserta una nueva (`vigente_desde = ahora`, `vigente_hasta = NULL`), en una
  transacción.
- La participación vigente en un período es la fila con
  `vigente_desde <= fin(periodo)` y (`vigente_hasta IS NULL` o
  `vigente_hasta > fin(periodo)`).
- **Se distribuye con el snapshot del fin del período**, no con el valor
  actual. Un período cerrado no cambia si luego se edita la participación.
- Si no hay fila para un hijo, su porcentaje es 0; el padre conserva ese
  disponible.

## B. Entidad desactivada

**Propuesta:** **suspensión con escrow al padre**.

- La asignación del hijo inactivo se conserva (no se borra).
- En la distribución, el hijo inactivo no recibe monto; su porcentaje queda
  en el padre (retenido/escrow).
- Al reactivar:
  - si la asignación sigue cabiendo en el disponible del padre, se restaura;
  - si el padre cambió y ya no cabe, la asignación queda en 0 y se exige
    reasignación con auditoría.
- El movimiento de una entidad inactiva no se permite hasta reactivarla.
- La desactivación y la reactivación se auditan (P0).

Esto mantiene la suma 100%: el monto del hijo inactivo no desaparece; lo
recibe el padre mientras dure la suspensión.

## C. Movimiento de entidad

**Propuesta:** **rechazar** el movimiento si la participación actual no cabe en
el disponible del nuevo padre.

- El endpoint de movimiento valida `porcentaje_hijo <= disponible_nuevo_padre`.
- Si no cabe, 422 con `maximo_permitido_bps` y la lista de ajustes necesarios.
- No se ajusta automáticamente ni se aplica cascada silenciosa.
- Si el movimiento se hace por una operación de árbol (mover banca de master,
  agencia de grupo), la validación corre en la misma transacción y revierte
  todo si falla.
- El movimiento se audita con porcentaje antes/después y motivo.

**Alternativa descartada:** cascada B automática. Se descarta para
participación porque un ajuste automático cambia el reparto de dinero sin una
decisión explícita.

## D. Redondeo

**Propuesta:** **largest remainder** (resto mayor), residuo al **root**.

- El cálculo trabaja en la unidad mínima de la moneda (centavos).
- Se reparte la parte entera por porcentaje; el residuo se asigna en orden de
  mayor resto; los empates se resuelven por id ascendente.
- Si el residuo queda después de repartir, va al `super_master` (root).
- Si se distribuye un subárbol (no el árbol completo), el residuo va al
  ancestro raíz de ese subárbol.
- El resultado siempre suma exactamente el monto de entrada.

## E. Hijo con 0% asignando a sus hijos

**Propuesta:** no. Un nodo con `asignado = 0` no puede asignar a sus hijos
(`disponible = 0`). La validación es la misma suma cero: `suma(hijos) <= 0`
implica que todos deben ser 0. La UI deshabilita la edición.

## F. Momento del cambio

**Propuesta:** se puede cambiar en cualquier momento, con historial.

- El cambio aplica desde `ahora`; no reescribe períodos anteriores.
- La distribución de un período usa el snapshot de su fin.
- Un cambio dentro del período en curso afecta la distribución de ese período
  solo si se hace antes del cierre; el cierre congela el snapshot.
- Se audita cada cambio (P0) con actor, hijo, padre actual, antes/después y
  motivo.

## G. Campo legacy `juego_limites.participacion`

**Propuesta:** se deja como **legacy deprecado**, no se usa para D-13 y no se
migra.

- Sigue existiendo en la tabla y en la API de límites para no romper el panel
  actual, pero se marca como “no usar para reparto”.
- La participación de ganancias vive solo en `participaciones`.
- Se puede retirar en una fase posterior cuando el panel de límites deje de
  mostrarlo.

## H. Precisión y contrato

- Internamente: **basis points enteros** (0..10000), sin floats.
- La API acepta `porcentaje` como decimal con hasta 2 decimales (ej. `12.5`) y
  lo convierte a bps; también acepta `porcentaje_bps` entero.
- La respuesta devuelve ambos: `porcentaje_bps` y `porcentaje` (string con 2
  decimales) para evitar errores de punto flotante en el panel.
- No se permiten negativos ni >100%.

## I. Modelo de distribución

La distribución recorre el árbol desde el root:

```text
monto_nodo = monto_total * asignado_nodo / 10000
  (el root tiene asignado = 10000)
para cada hijo activo:
  monto_hijo = monto_nodo * porcentaje_hijo / 10000
  el resto (retenido + hijos inactivos) queda en el nodo
```

- Un nodo inactivo no recibe; su parte se acumula en el padre.
- Un nodo activo sin hijos recibe su monto y termina la rama.
- La suma de todos los montos entregados + retenidos = monto total.
- El resultado incluye, por entidad: `monto`, `porcentaje_efectivo_bps`,
  `retenido_bps` y `origen` (activo/inactivo/suspendido).

## J. API propuesta

```text
GET  /api/v1/entidades/{tipo}/{id}/participacion
     → { asignado_bps, retenido_bps, disponible_bps, hijos: [...], historial? }

PUT  /api/v1/participaciones/{hijoTipo}/{hijoId}
     → { porcentaje, reason_code, reason_text }
     (el padre se deriva del árbol actual)

GET  /api/v1/participaciones/{hijoTipo}/{hijoId}/historial
     → filas de vigencia

GET  /api/v1/entidades/{tipo}/{id}/participacion/arbol
     → subárbol visible (solo lectura para ancestros)

POST /api/v1/participaciones/simular
     → { monto, moneda, periodo, raiz? } → distribución sin persistir
```

- `PUT` valida suma cero contra el padre actual, movimiento, estado activo y
  disponible; 422 con `maximo_permitido_bps`.
- Autorización: el padre asigna a sus hijos directos; un ancestro puede ver su
  subárbol; un hijo no edita al padre; sin rol → 403.
- No se expone un endpoint de “calcular ganancias”: el sistema que calcula el
  monto llama al `DistribuidorGanancias` o a la simulación.

## K. Kernel vs app

**Kernel puro (`Lotto\Kernel\Participaciones`):**

- `Porcentaje` (bps), `Periodo`, `Asignacion`, `ArbolParticipacion`;
- `PoliticaParticipacion` (asignar, validar suma cero, disponible, retenido);
- `DistribuidorGanancias` + `ReglaRedondeo` (largest remainder);
- `ResultadoDistribucion` (montos por entidad + retenidos);
- tests puros: suma cero, herencia, movimiento, inactivo, redondeo.

**App:**

- tablas `participaciones` (historial) y lectura del árbol actual;
- repositorio Eloquent, transacciones, auditoría;
- endpoints y panel.

## L. Dependencias

- Requiere el árbol actual (`ResolverNodo`/`AlcanceService`) para derivar el
  padre, igual que D-01/D-04.
- No requiere el cálculo de ganancias ni `PremiosEngine`.
- El panel F3b-11 consume la API de la sección J; sin ella no se implementa.

## M. Preguntas que se mantienen para aprobación

1. ¿Historial append-only con snapshot al fin del período? **Recomendado:** sí.
2. ¿Entidad desactivada: suspensión con escrow al padre? **Recomendado:** sí.
3. ¿Movimiento: rechazar si no cabe, sin cascada automática?
   **Recomendado:** sí.
4. ¿Redondeo largest remainder con residuo al root? **Recomendado:** sí.
5. ¿Hijo con 0% no puede asignar? **Recomendado:** sí.
6. ¿Cambios en cualquier momento con historial? **Recomendado:** sí.
7. ¿`juego_limites.participacion` queda legacy deprecado? **Recomendado:** sí.

---

# Modelo 2026-12-09 — participación por juego; retiro de tasas/comisiones

**Estado:** implementado en F3b-10a/10b/10c y F3b-11 (2026-12-09).
**Reemplaza:** el modelo de `porcentaje_pago`/tasas de comisión por nivel.

## A. Qué se elimina

- `juego_limites.porcentaje_pago` como tasa de comisión.
- `ComisionDefault` (comisión global por moneda).
- `ComisionService::tasaPropia/tasaEfectiva/tasaLiquidable/topePorTipo`.
- `ComisionController` (`/comisiones/defaults`, `/comisiones/consulta`).
- La página `/comisiones` del panel y sus reportes/cierres asociados.
- El conocimiento hardcodeado `animalitos=16`, `tripletas=25`, `TOPES`.

La participación pasa a ser **el único mecanismo de reparto**. No hay una
“tasa” paralela.

## B. Qué queda en límites por juego

`juego_limites` conserva solo límites operativos:

```text
juego_id, banca_id, grupo_id, taquilla_id, moneda,
limite_minimo, limite_maximo, limite_tiempo (si aplica)
```

Y el `% Participación` deja de ser una columna de límite: es una vista del
módulo de participaciones.

## C. Modelo de participación

```text
participaciones
  id
  padre_tipo / padre_id        (padre en el momento de la asignación)
  hijo_tipo / hijo_id
  juego_id                     (NULL = global; fila = por juego)
  porcentaje_bps               (0..10000)
  vigente_desde / vigente_hasta
  created_by / updated_by
  timestamps
```

- **Global:** `juego_id = NULL`; aplica al total del sistema.
- **Por juego:** `juego_id = X`; aplica a la ganancia de ese juego.
- **Precedencia propuesta:** si existe fila por juego, manda; si no, se hereda
  la global. El árbol se resuelve por la cadena actual de la entidad.
- El root (`super_master`) tiene 100% global y 100% por juego.
- Un padre asigna a sus hijos directos; la suma de hijos ≤ su asignado; el
  resto es retenido.
- No hay `porcentaje_pago` ni tope por tipo: el único techo es el asignado del
  padre.

## D. Monto a repartir

El módulo **no calcula ganancias**. Recibe un monto ya calculado:

```text
ganancia_juego = ventas_del_juego - premios_pagados_del_juego
ganancia_total = ventas_totales - premios_pagados_totales
```

- **Gasto = premios devengados** (decisión 2026-12-09): el premio se registra
  al marcar el ticket como ganador, aunque después quede vencido o no se
  reclame. No se restan costos operativos ni impuestos en esta versión.
- `CalculadoraGanancias` es una interfaz del sistema; si mañana se agregan
  otros gastos, se implementan ahí sin cambiar el distribuidor.
- `DistribuidorGanancias::distribuir(monto, juego_id|null, periodo)` usa el
  árbol global o el del juego y devuelve montos por entidad + retenidos.
- Se puede distribuir la ganancia de un juego o la del sistema completo.
- Si se distribuye el total, se usa el árbol global; si se distribuye por
  juego, se usa el árbol del juego (con fallback global).

## E. Panel de límites

La tabla pasa de:

```text
Juego | Moneda | Mínimo | Máximo | % Pago
```

a:

```text
Juego | Moneda | Mínimo | Máximo | % Participación
```

- `% Participación` se lee/escribe en el módulo de participaciones, no en
  `juego_limites`.
- En modo entidad, muestra la participación **de esa entidad** en cada juego
  (asignada por su padre). Es solo lectura para el hijo.
- En modo scope (padre viendo a sus descendientes), el padre puede editar la
  participación de cada hijo por juego.
- La pestaña “Participación” (F3b-11) muestra el árbol completo y el retenido.
- El schema del tipo de juego declara la columna con
  `source: participaciones`.

## F. Kernel

### `Lotto\Kernel\Participaciones`

- `Porcentaje` (bps), `Periodo`, `Participacion` (con `juegoId` nullable).
- `ArbolParticipacion` (global + por juego, con precedencia).
- `PoliticaParticipacion` (suma cero, disponible, retenido, movimiento).
- `DistribuidorGanancias` + `ReglaRedondeo`.
- Tests puros: global, por juego, fallback, suma cero, inactivos, redondeo.

### `Lotto\Kernel\Limites` / `Juegos`

- `TipoJuego` + `CampoLimite` + `limites_schema`.
- Columnas de límites operativos; `% Participación` delega en
  `Participaciones`.

## G. Impacto en lo existente

| Pieza | Acción |
|---|---|
| `juego_limites.porcentaje_pago` | Eliminar/migrar; no se usa más |
| `ComisionDefault` / `ComisionController` | Retirar |
| `ComisionService` | Retirar; reemplazar usos por participación |
| `ApuestaService` / `CierreService` | Reemplazar cálculo de comisión por distribución de participación |
| `ComisionReporte` / `ComisionCierre` | Reemplazar por reportes de participación |
| Panel `/comisiones` | Retirar o renombrar a `/participaciones` |
| Tests de comisiones | Reescribir como tests de participación |
| `TOPES` / `topePorTipo` | Retirar; el techo es el padre |

## H. Slices propuestos

| Slice | Contenido | Depende de |
|---|---|---|
| **F3b-05c** | Catálogo `tipos_juego` + schema dinámico | F3b-05b |
| **F3b-05d** | Retirar tasa/comisión de límites y `% Pago`; dejar `% Participación` como vista | F3b-05c |
| **F3b-10a** | Kernel de participación global + por juego (sin comisiones) | F3b-04/05 |
| **F3b-10b** | Monto a repartir + distribución por juego/total + reporte | F3b-10a |
| **F3b-10c** | Retirar `ComisionService`/reportes/panel y reemplazar por participación | F3b-10b |
| **F3b-11** | Panel de participación (árbol, % por juego, retenido, historial) | F3b-10b, F3b-08b |

## I. Decisiones que faltan

1. **Atribución de premios**: ¿un premio pagado en febrero por un sorteo de
   enero actualiza la ganancia de enero (período del sorteo) o la de febrero
   (fecha de pago)? **Recomendado:** período del sorteo/apuesta, para que el
   cierre del período refleje sus premios aunque se paguen después.
2. **Precedencia global vs por juego**: ¿la fila por juego reemplaza la global
   o se suma? **Recomendado:** reemplaza; si no hay fila por juego, hereda la
   global.
3. **Alcance del retiro**: ¿se eliminan también los reportes/cierre de
   comisiones, o solo la tasa por nivel? **Recomendado:** reemplazarlos por
   reportes de participación.
4. **Reparto total vs suma de juegos**: si se distribuye la ganancia total, ¿se
   usa el árbol global o se suman las distribuciones por juego? **Recomendado:**
   árbol global para el total; por juego para cada juego.

## J. Consulta de ganancias (sin distribución persistida)

La distribución es una **consulta**, no un asiento contable:

- No se crea una tabla `distribuciones` ni se congela un resultado.
- Cada consulta recalcula:

```text
ventas(período, juego) − premios_pagados(período, juego) = ganancia
```

- Si se pagan nuevos premios de un período, la próxima consulta muestra la
  ganancia actualizada de ese período. No hay que “reabrir” ni “re recalcular”
  un asiento; simplemente se vuelve a consultar.
- La consulta puede ser por juego o por total del sistema.
- **Porcentajes:** se usa el árbol vigente al cierre del período consultado
  (recomendado), no el árbol actual. Así un cambio posterior de participación
  no reescribe la historia; solo cambian los montos si aparecen nuevos premios.
  Si el producto prefiere el árbol actual, es un cambio de una línea en el
  resolvedor.
- La consulta devuelve: ventas, premios pagados, ganancia, distribución por
  entidad y retenidos. No persiste nada.
- El cierre de caja puede mostrar la consulta del período; no genera una
  comisión ni un asiento de participación.

### K. Premios vencidos o impagos (2026-12-09)

- La ganancia se calcula con **premios totales/devengados**: todos los premios
  ganados, registrados al marcar el ticket como ganador, pagados o no. Un premio
  que vence sin pagarse sigue restando.
- El efectivo del premio impago queda en la agencia; no se reparte.
- La consulta visible solo muestra **premios pagados**. El monto total y el
  vencido no se exponen en la respuesta del panel.
- El monto vencido se conserva en `detalle_apuestas.premio_ganado(_usd)` y se
  registra en la auditoría `ticket.expired` (`premios_bs`, `premios_usd`).

### L. Corrección 2026-12-26 — porcentajes relativos al padre

**Reemplaza** las fórmulas absolutas de las secciones históricas
(`suma(hijos) <= asignado(padre)` y `retenido = asignado - suma(hijos)`).

Cada `porcentaje_bps` guardado para un hijo es **relativo a la participación
del padre**, no puntos porcentuales del total del sistema:

```text
super_master: efectivo 100% = 1.000.000
Master M1:    10% sobre super_master = 100.000
Banca B1:      5% sobre Master M1 = 5.000 (0,5% efectivo del total)

Master M1 retiene 95.000 y el super_master retiene 900.000.
```

Reglas vigentes:

- La suma de los hijos directos de un nodo no puede superar el **100% de la
  participación de ese nodo** (`10000 bps`).
- El retenido relativo de un nodo es `10000 − suma(porcentajes de hijos)`.
- Bajar el porcentaje de un hijo escala el monto de todo su subárbol; no
  reescribe los porcentajes relativos de sus descendientes.
- Los porcentajes bajo un nodo con participación efectiva 0 quedan
  **latentes**: se guardan y se validan, pero no reciben monto hasta que un
  ancestro recupere participación.
- Un hijo inactivo no recibe monto; su parte queda retenida por el padre.
- La fila por juego reemplaza a la global y el snapshot se resuelve al
  cierre del período, como ya estaba definido.

Hay dos consultas distintas:

- **Asignada** (`GET /participaciones/consulta`): reparte la ganancia total
  del sistema desde el `super_master` y proyecta la tajada del subárbol
  consultado. Consultar desde el super, un master o una banca es consistente.
- **Generada** (`GET /participaciones/consulta-generada`): reparte solo la
  ganancia de las taquillas del subárbol consultado. Es un reporte de
  resultado local, no la asignación de participación del sistema.

Como esta etapa se construye sobre una base limpia, no hay migración de
filas entre la semántica absoluta anterior y esta semántica relativa.
