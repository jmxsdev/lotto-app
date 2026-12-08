# Diseño — Configuración heredada por árbol

**Estado:** borrador de diseño para D-04 (no implementado).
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

### 3.4 Validación de override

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
| `monedas_permitidas` | subset | super → master → banca → grupo → agencia → taquilla | subset | hijo ⊆ padre | super `{bs,usd}` → master `{bs}` → banca solo puede `{bs}` |
| `vigencia_premios` | entero (días) | super → master → banca → grupo → taquilla | ceiling | hijo ≤ padre | super 30 → master 20 → banca 15 |
| `tiempo_eliminacion` | entero (minutos) | super → master → banca → grupo → taquilla | ceiling | hijo ≤ padre | super 120 → master 60 → banca 30 |
| `max_ventas_totales_bs` | decimal (Bs/periodo) | super → master → banca → grupo → agencia → taquilla | ceiling | hijo ≤ padre | super 100 → master 90 → banca 80 |
| `limite_maximo_apuesta` | decimal | banca → grupo → taquilla (hoy `JuegoLimite`) | ceiling | hijo ≤ padre | banca 100 → grupo 80 → taquilla 50 |
| `limite_minimo_apuesta` | decimal | banca → grupo → taquilla | floor | hijo ≥ padre | banca 10 → grupo 20 → taquilla 30 |
| `config` JSON | — | — | — | No usar para configuración operativa | Se reemplaza por parámetros tipados |

**Por confirmar:** qué parámetros aplican a agencia y taquilla; si `vigencia_premios`
y `tiempo_eliminacion` también se configuran en master/super; y si
`max_ventas_totales_bs` es diario, mensual o por período de cierre.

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

Este es el punto de decisión más delicado. Ejemplo: el super_master baja
`max_ventas_totales_bs` de 100 a 85, pero M1 tiene 90 y B1 tiene 80.

Opciones:

| Opción | Qué hace | Ventaja | Coste |
|---|---|---|---|
| A. Rechazar | 422 si algún descendiente quedaría inválido; lista los conflictos | Consistencia fuerte, sin sorpresas | Hay que ajustar hijos antes |
| B. Clampear | Baja automáticamente los overrides inválidos al nuevo techo | Un solo cambio | Cambia configuraciones sin que el hijo lo pida |
| C. Invalidar | Deja los valores, marca inválidos y bloquea operaciones hasta corregir | No pierde información | Estado inconsistente temporal |

**Recomendación:** A por defecto; B solo con un flag explícito de cascada y
auditoría. La opción C se puede usar si el producto necesita que el cambio del
padre sea inmediato y los hijos se corrijan después.

## 7. Autorización

Con D-01 (la autorización sigue el árbol actual):

- una entidad puede editar su propia configuración dentro de los límites del
  padre;
- un ancestro puede editar la configuración de un descendiente dentro de sus
  propios límites;
- un hijo no puede editar a un ancestro;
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

1. ¿La restricción es solo techo, o también piso y subconjunto? La propuesta
   usa ceiling/floor/subset según el parámetro.
2. ¿Qué pasa cuando un padre baja un límite por debajo de un hijo? ¿A, B o C?
3. ¿`max_ventas_totales_bs` es diario, mensual, por cierre o acumulado? ¿Aplica
   por juego o al total de la entidad?
4. ¿Qué parámetros aplican a agencia y taquilla?
5. ¿Un padre puede editar el override de un hijo, o solo definir su propio
   valor y el hijo se autorregula?
6. ¿Se necesita caché/materialización para validar ventas en cada apuesta?
7. ¿La configuración se audita con aprobación o solo con registro?

## 12. Primer slice sugerido

1. Catálogo + tabla + resolver/validador para `monedas_permitidas`,
   `vigencia_premios`, `tiempo_eliminacion` y `max_ventas_totales_bs`.
2. Tests de dominio puro en el kernel (herencia, subset, ceiling, floor).
3. Adaptador Eloquent + backfill de las columnas actuales.
4. Endpoints de configuración y adaptación de los controllers existentes.
5. Recién después, UI/panel.

Sin tocar código todavía: este documento es la base para decidir D-04.
