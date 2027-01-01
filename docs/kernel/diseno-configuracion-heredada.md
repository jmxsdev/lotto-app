# Diseño — Configuración heredada por árbol

**Estado:** D-04 tomada (2026-12-07); implementada (F3b-05/06/08) y reforzada en la remediación F3b (2026-12-15): runtime sobre la cadena completa, `null` borra el override, `DELETE` de configuración por clave, restricción por nivel y validación de valores; `max_ventas_totales` retirado del catálogo kernel (A13, ver §6.1 del diseño del panel).
**Fecha:** 2026-12-07.
**Decisión relacionada:** `decisiones-pendientes.md` D-04.
**Alcance:** configuración de entidades (límites, monedas, vigencias, tiempos)
con herencia y overrides restringidos por el padre.

## 1. Problema

La configuración está dispersa y solo cubre parte del árbol:

| Parámetro | Dónde vive hoy | Cómo se resuelve |
|---|---|---|
| `monedas_permitidas` | bancas y grupos | Intersección banca ∩ grupo en `ApuestaService` |
| `vigencia_premios` | bancas, grupos y taquillas | COALESCE; `GrupoController` valida grupo ≤ banca |
| `tiempo_eliminacion` | taquillas, grupos y bancas | COALESCE taquilla → grupo → banca → 5 |
| `JuegoLimite` | banca, grupo y taquilla | Hijo max ≤ padre max; hijo min ≥ padre min |
| `banca.config` | banca | JSON libre, sin semántica ni herencia |
| `masters` / `super_masters` | — | No tienen configuración |

La banca puede editar su ficha, pero no existe un modelo único para que
cualquier entidad configure su árbol dentro de los parámetros del padre.

## 2. Principio de dominio

Cada entidad tiene **overrides propios** y **hereda** la configuración efectiva
de su ancestro. Un hijo puede:

- no definir un parámetro → hereda el valor efectivo del padre;
- definir un valor → debe respetar el modo de restricción del parámetro.

El padre define el techo, el piso o el conjunto permitido; el hijo se mueve
dentro. No puede ampliar lo que el padre limitó.

## 3. Modelo propuesto

### 3.1 Catálogo de parámetros

Cada parámetro declara:

| Campo | Ejemplo |
|---|---|
| `clave` | `monedas_permitidas`, `max_ventas_totales_bs` |
| `tipo` | `subset`, `entero`, `decimal`, `booleano`, `duracion` |
| `niveles` | en qué entidades aplica |
| `modo` | `coalesce`, `subset`, `ceiling`, `floor`, `range`, `fixed` |
| `unidad` / `periodo` | días, minutos, Bs/día, Bs/mes |
| `default` | valor si nadie lo define |

### 3.2 Almacenamiento

Tabla genérica `configuraciones_entidad`:

```text
id
entidad_tipo   (super_master | master | banca | grupo | agencia | taquilla)
entidad_id
clave
valor          (JSON tipado por el catálogo)
created_by
updated_by
created_at / updated_at
unique(entidad_tipo, entidad_id, clave)
```

Ventaja: no hay que agregar columnas a cada tabla y masters/super_masters
pueden configurar. Las columnas actuales (`monedas_permitidas`,
`vigencia_premios`, `tiempo_eliminacion`) se migran a filas o se mantienen como
caché materializada (decisión de implementación).

### 3.3 Resolución efectiva

`ConfiguracionEfectiva::para(entidad)`:

1. Recorre la cadena desde la entidad hasta `super_master`.
2. Para `coalesce`: toma el override más cercano; si no hay, el default.
3. Para `subset`: intersecta los conjuntos de todos los ancestros.
4. Para `ceiling`: toma el override más cercano, validando `hijo ≤ padre`.
5. Para `floor`: toma el override más cercano, validando `hijo ≥ padre`.
6. Devuelve `valor`, `origen` (propio/heredado/default) y `limites` del padre.

### 3.4 Resolución dinámica, sin `parent_id`

Las filas de configuración **no guardan un `parent_id`** ni copian valores del
padre. El valor efectivo se resuelve por la **cadena actual** de la entidad:

- si la entidad se mueve de subárbol, la próxima resolución usa el nuevo padre;
- no se conserva la configuración del árbol anterior;
- si el movimiento deja overrides inválidos, se aplica la misma política B
  (advertencia, cascada y auditoría) o se rechaza el movimiento;
- esto evita el error de atar la configuración a un id padre específico, igual
  que pasaba con la creación de entidades.

### 3.5 Validación de override

Al crear/editar una configuración:

- `subset`: `hijo ⊆ padre`; si el padre no permite USD, el hijo no puede
  habilitarlo.
- `ceiling`: `hijo ≤ padre`; si el padre tiene 90, el hijo no puede poner 95.
- `floor`: `hijo ≥ padre`; si el padre tiene mínimo 10, el hijo no puede poner 5.
- `range`: el valor debe caer dentro del rango efectivo del padre.
- `fixed`: no se puede overridear.

Error `422` con el parámetro, el valor del hijo y el límite del padre.

## 4. Matriz propuesta

| Parámetro | Tipo | Niveles | Modo | Regla | Ejemplo |
|---|---|---|---|---|---|
| `monedas_permitidas` | subset | super → master → banca → grupo | subset | hijo ⊆ padre | super `{bs,usd}` → master `{bs}` → banca solo puede `{bs}` |
| `vigencia_premios` | entero (días) | super → master → banca → grupo | ceiling | hijo ≤ padre | super 30 → master 20 → banca 15 |
| `tiempo_eliminacion` | entero (minutos) | super → master → banca → grupo → agencia → taquilla | ceiling | hijo ≤ padre | super 120 → master 60 → banca 30 |
| ~~`max_ventas_totales_bs`~~ | **Retirado (F3b-05d/A13)** | — | — | El máximo de ventas es `juego_limites.limite_maximo` por juego y moneda (contador A); ya no existe como parámetro de entidad | — |
| `limite_maximo_apuesta` | decimal | seis niveles: super → master → banca → grupo → agencia → taquilla (R4: `juego_limites` por `entidad_tipo`/`entidad_id`) | ceiling | hijo ≤ padre | banca 100 → grupo 80 → taquilla 50 |
| `limite_minimo_apuesta` | decimal | seis niveles (R4) | floor | hijo ≥ padre | banca 10 → grupo 20 → taquilla 30 |
| ~~`participacion`~~ | **Retirada** | — | — | Vive en el módulo `participaciones` (D-13), no en `juego_limites` | — |
| `limite_tiempo` | entero | seis niveles (R4) | ceiling | hijo ≤ padre | banca 60 → grupo 40 → taquilla 20 |
| `config` JSON | — | — | — | No usar para configuración operativa | Se reemplaza por parámetros tipados |

**Por confirmar:** qué parámetros aplican a agencia y taquilla; si `vigencia_premios`
y `tiempo_eliminacion` también se configuran en master/super; y el período de
`max_ventas_totales_bs`.

### 4.1 `max_ventas_totales_bs`: global masivo y override por juego

El límite base se define **por juego**. El global de la entidad es una
**configuración masiva por defecto** para todos sus juegos:

- al definir el global, todos los juegos quedan con ese valor;
- si la entidad edita un juego específico, ese juego usa su valor propio y los
  demás conservan el global;
- el valor específico puede ser **mayor o menor** que el global;
- el único techo es el límite efectivo del **padre**: tanto el global como el
  override deben ser ≤ padre;
- no se suman;
- el período es **acumulado**: no se reinicia por día, mes ni cierre.

Ejemplo:

```text
padre master = 90
banca global = 80          → todos los juegos a 80
banca juego X = 85         → juego X 85, los demás 80 (85 ≤ 90)
banca juego Y = 95         → inválido (95 > 90)
```

Si la banca quiere todos sus juegos en 85, define el global en 85 (≤ 90) y
luego puede bajar algún juego en particular.

El contador de ventas usa la opción A (entidad + juego + moneda, sumando
taquillas). La participación de ganancias (suma cero, árbol padre→hijo) es un
módulo separado: [`diseno-participaciones.md`](diseno-participaciones.md). El
campo `juego_limites.participacion` es legacy y no es ese concepto.

### 4.2 Límites por juego

Los límites por juego se configuran por **juego** y por **moneda** (BS/USD).

Campos aceptados en este módulo (`juego_limites`):

- `limite_minimo`
- `limite_maximo`
- `limite_tiempo`

Validación:

- `limite_maximo` hijo ≤ padre;
- `limite_minimo` hijo ≥ padre;
- `limite_tiempo` hijo ≤ padre.

`porcentaje_pago`, `fraccion` y comisiones están **retirados** (F3b-05d/10c);
`participacion` vive en el módulo `participaciones` (D-13), no en `juego_limites`.

`vigencia_premios` no es un límite por juego: es un parámetro de entidad (días)
y se rige por la matriz general de herencia.

## 5. Ejemplo completo

Configuración del super_master:

```text
max_ventas_totales_bs = 100
monedas_permitidas    = {bs: true, usd: true}
vigencia_premios      = 30
tiempo_eliminacion    = 120
```

El master M1 configura:

```text
max_ventas_totales_bs = 90
monedas_permitidas    = {bs: true, usd: false}
vigencia_premios      = 20
tiempo_eliminacion    = 60
```

La banca B1 configura:

```text
max_ventas_totales_bs = 80
monedas_permitidas    = {bs: true}
vigencia_premios      = 15
tiempo_eliminacion    = 30
```

El grupo G1 configura:

```text
max_ventas_totales_bs = 70
vigencia_premios      = 10
tiempo_eliminacion    = 20
```

La agencia A1 configura:

```text
max_ventas_totales_bs = 60
```

La taquilla T1 configura:

```text
max_ventas_totales_bs = 50
```

Resultados:

- T1 tiene un máximo efectivo de 50; no puede poner 51.
- G1 no define monedas: hereda `{bs: true}` de B1; no puede habilitar USD
  porque el master lo deshabilitó.
- Si B1 intenta `max_ventas_totales_bs = 95`, recibe 422: el padre M1 tiene 90.
- Si B1 intenta `monedas_permitidas = {bs: true, usd: true}`, recibe 422: el
  padre M1 no permite USD.
- Si B1 no define `vigencia_premios`, hereda 20 de M1.

## 6. Cambio de un padre con hijos configurados

**Decisión:** opción **B (cascada)**, con confirmación y auditoría.

Cuando un padre cambia un parámetro:

1. Se calcula el nuevo valor efectivo.
2. Se listan los descendientes afectados.
3. Se muestra una advertencia: “Esto modificará N entidades: …”.
4. Al confirmar, se aplica en una transacción:
   - si el nuevo límite es **menor**, los overrides de los hijos que queden por
     encima se ajustan al nuevo límite (clamp);
   - si el nuevo límite es **mayor**, los hijos sin override heredan el nuevo
     valor automáticamente; los hijos con override se mantienen si siguen
     siendo válidos;
   - cada cambio se audita con actor, entidad, clave, antes/después y motivo.
5. Si algo falla, rollback completo.

**Decidido:** al **subir** el padre se mantienen los overrides de los hijos;
un aumento del padre no relaja automáticamente a un hijo que había elegido un
límite más bajo. Solo se actualizan los hijos que heredan (sin override).

**Movimiento de entidad:** si una entidad cambia de subárbol, se recalcula
contra el nuevo padre; no se conserva la configuración del árbol anterior. Si
sus overrides o los de sus descendientes quedan inválidos, se aplica la misma
política B (advertencia, cascada y auditoría) o se rechaza el movimiento.

Ejemplo de advertencia:

```text
Vas a cambiar max_ventas_totales_bs de 100 a 85.
Se modificarán 2 entidades:
- Master M1: 90 → 85
- Banca B1: 90 → 85
¿Continuar?
```

## 7. Autorización

Con D-01 (la autorización sigue el árbol actual):

- una entidad puede editar su propia configuración dentro de los límites del
  padre;
- un ancestro puede editar el override de un descendiente, pero el valor debe
  respetar el límite efectivo del ancestro. Ejemplo: master 90 puede fijar
  banca 80 o 85; no puede fijar 95. La banca también puede editar su propio 80;
  no puede subir a 95. Un hijo no puede editar a un ancestro;
- todo cambio queda auditado con actor, entidad, clave, antes/después y motivo.

La banca puede gestionar **toda su configuración**, no solo contacto, pero
siempre dentro de los parámetros del master. El master no puede saltarse los
del super_master.

## 8. API propuesta

```text
GET    /api/v1/entidades/{tipo}/{id}/configuracion
       → overrides propios + valor efectivo + origen + límites del padre

PUT    /api/v1/entidades/{tipo}/{id}/configuracion
       → upsert de overrides; 422 si viola la restricción

DELETE /api/v1/entidades/{tipo}/{id}/configuracion/{clave}
       → elimina el override y vuelve a heredar

GET    /api/v1/configuracion/catalogo
       → claves, tipos, niveles, modos y defaults
```

Los endpoints actuales de banca/grupo/taquilla pueden adaptarse a este modelo o
mantener sus columnas como compatibilidad mientras se migra.

## 9. Kernel vs app

- **Kernel puro (`lotto/kernel`):** `Configuracion`, `ParametroConfiguracion`,
  `PoliticaHerencia` (resolver + validar). Sin Eloquent, sin DB.
- **App / `kernel-laravel`:** tabla `configuraciones_entidad`, repositorio,
  adaptador de entidades, caché.
- Esto es una funcionalidad nueva; no entra en Fase 3. Encaja en F4/F5 o en un
  slice propio de configuración.

## 10. Migración

1. Crear `configuraciones_entidad` y el catálogo.
2. Backfill de `bancas.monedas_permitidas`, `bancas.vigencia_premios`,
   `bancas.tiempo_eliminacion`, `grupos.*` y `taquillas.*` a filas.
3. Agregar filas de master/super_master (vacías o con defaults).
4. Migrar `JuegoLimite` o dejarlo como tabla especializada con la misma
   validación de restrictividad.
5. Mantener las columnas actuales como caché materializada solo si la
   performance lo exige; si no, eliminarlas después del backfill.

## 11. Preguntas abiertas

1. ¿El contador acumulado se lleva por **entidad y juego** (sumando las ventas
   de sus taquillas) o por **taquilla y juego**?
2. ¿La `participacion` del hijo debe ser ≤ padre o dentro de un rango?
3. ¿Se necesita caché/materialización para validar ventas en cada apuesta?
4. ¿La configuración se audita con aprobación o solo con registro?
5. ¿La migración de las columnas actuales va a tabla genérica o se mantienen
   como caché materializada?

**Ya decidido:** período acumulado; global de entidad como configuración masiva
y techo de overrides por juego; límites por juego/moneda con mínimo, máximo y
participación; sin `parent_id`, resolución por cadena actual; niveles de
agencia/taquilla (solo tiempo y máximo de ventas); cascada B con advertencia y
auditoría; el padre puede editar el override de un hijo dentro de su propio
límite; al subir el padre se mantienen los overrides de los hijos.

## 12. Primer slice sugerido

1. Catálogo + tabla + resolver/validador para `monedas_permitidas`,
   `vigencia_premios`, `tiempo_eliminacion` y `max_ventas_totales_bs`.
2. Tests de dominio puro en el kernel (herencia, subset, ceiling, floor).
3. Adaptador Eloquent + backfill de las columnas actuales.
4. Endpoints de configuración y adaptación de los controllers existentes.
5. Recién después, UI/panel.

Sin tocar código todavía: este documento es la base para decidir D-04.

---

## 13. Corrección 2026-12-09 — no hay “máximo global de entidad”

La lectura correcta de D-04 es:

- **No existe un valor global de entidad** para `max_ventas_totales` ni para
  los límites por juego.
- El máximo es siempre por **juego y moneda**, en `juego_limites`:
  `limite_minimo`, `limite_maximo`, `porcentaje_pago`, `limite_tiempo`.
- Lo que el producto llama “global” es una **acción masiva de UI**: el usuario
  escribe un valor y el panel lo aplica a todos los juegos, escribiendo una
  fila por juego. La base nunca guarda un “máximo de la entidad”.
- El techo de un hijo es el `limite_maximo` del padre **para ese mismo juego**;
  no hay un techo global que se sume o promedie.
- `configuraciones_entidad` queda solo para parámetros de entidad:
  `monedas_permitidas`, `vigencia_premios`, `tiempo_eliminacion`.
- `max_ventas_totales` y `limite_*` salen del catálogo de configuración de
  entidad. La primera ola de F3b-05/05b los incluyó; se corrigen en F3b-05d.
- `JuegoLimite` sigue siendo la tabla especializada de límites por juego; no se
  migra a `configuraciones_entidad`.
- El contador de ventas (F3b-06) valida contra `JuegoLimite.limite_maximo` del
  juego y moneda, no contra un máximo de entidad.

### Ejemplo

```text
Banca B1:
  Lotto Activo: limite_maximo = 500
  Triple Zulia: limite_maximo = 800

“Aplicar 800 a todos los juegos”:
  escribe 800 en la fila de cada juego; la base queda con N filas.
  Luego se puede volver a poner Lotto Activo en 500 sin tocar las demás.
```

### Impacto en slices

- **F3b-05d (nuevo):** quitar `max_ventas_totales`/`limite_*` de la configuración
  de entidad, ajustar la API y el panel, y dejar `JuegoLimite` como fuente.
- **F3b-08:** la pestaña “Configuración” muestra solo los tres parámetros de
  entidad y reutiliza el panel de límites por juego para el resto.
- **F3b-06c:** la integración del contador usa el límite por juego.
