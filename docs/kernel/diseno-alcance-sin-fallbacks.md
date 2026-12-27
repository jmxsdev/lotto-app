# Diseño — Alcance sin fallbacks legacy

Estado: **plan, sin implementar**. Rama base prevista: `limpieza/taquilla-con-agencia`
y, apilada encima, la limpieza de payload de límites (referencia genérica).
Este documento es el diseño de implementación del frente «alcance sin fallbacks»:
qué métodos legacy existen, qué hace cada uno cuando se lo invoca, cómo se
clasifica (dato imposible vs regla de negocio real) y en qué fases se retira
cada uno.

## Principio rector

Si el actor no se puede resolver como actor puro (sin operador activo o sin
raíces) o el recurso no se puede resolver como nodo (cadena jerárquica
incompleta), **se deniega**: `false` en decisiones booleanas, conjunto vacío
(`whereRaw('1 = 0')` o el mensaje de denegación ya existente) en listados.
Nunca se cae a una regla alternativa por rol.

Ya existe un camino puro y es el primario en todos estos métodos:
`AlcanceService` resuelve actor (`ResolverActor`) y nodo
(`ResolverNodo`), y decide con `PoliticaAlcance` del kernel puro
(`visibilidad`, `puedeGestionar`, `puedeOperar`, `puedeCrear`). Los métodos
`Legacy` son el *strangler* que quedó detrás de ese camino: solo se ejecutan
cuando el camino puro devuelve `null` o, en dos casos, por rol aunque el
camino puro podría resolver.

Excepciones que **no** son fallback legacy y se conservan:

- El principal de sistema (`system_admin`) con alcance global, resuelto por la
  política pura como actor de sistema.
- La autolectura de la ficha propia en `UserPolicy::view` (incluye taquilla).

## Inventario actual (AlcanceService, 2242 líneas)

| Método | Cuándo se invoca hoy | Qué hace al invocarlo | Clasificación |
|---|---|---|---|
| `applyToAuditoriaLegacy` (línea 331) | `applyToAuditoria`, rol master, cuando el actor puro no tiene raíces master | Acota por `User::masterBancaIds()` (pivot master↔bancas), ignorando el operador | Dato imposible: todo master nace con operador activo; sin operador no debe ver auditoría |
| `applyToUsuariosLegacy` (línea 516, público) | `applyToUsuarios`, cuando el alcance del actor es `null` o vacío | Implementación completa por rol contra `AmbitoDeUsuario` (que ya deriva del operador): `denegar` si falta el vínculo, salvo dos ramas: super/master delegan en helpers y taquilla se ve solo a sí misma (`where id = actor`) aun sin operador | Duplicado del camino puro en casi todas las ramas; la rama taquilla-solo-sí-misma es una fuga residual a decidir (ver D2) |
| `puedeOperarTaquillaLegacy` (línea 928) | Rol `agencia` **siempre** (aunque el camino puro resuelva) y resto de roles cuando el nodo o el actor no resuelven | Por rol: taquilla=sí misma, super/master/banca/grupo=subárbol por ids o `masterCanAccessBanca()`, agencia=su local **o cualquier taquilla de su grupo** | Mixto: la regla agencia→grupo es negocio real (D1); el resto duplica la política pura |
| `limiteVisibleLegacy` (línea 1784) | Roles `agencia` y `grupo` **siempre**, y resto de roles cuando `visibilidadDeRecurso` devuelve `null` | Agencia: ve el límite de su agencia, de sus taquillas, **de su grupo y de su banca** (herencia). Grupo: solo el de su grupo, por la columna `grupo_id` del límite. Resto: subárbol por columnas (`banca_id`, `super_master_id`, `masterCanAccessBanca()`) | Mixto: la herencia agencia→ancestros es regla real (D3); grupo y resto duplican el camino puro vía columnas legacy del límite |
| `apuestaVisibleLegacy` (línea 1859) | `apuestaVisible` cuando el camino puro devuelve `null` | Subárbol por ids recorriendo `taquilla.grupo.banca` | Duplica la política pura |
| `ticketVisibleLegacy` (línea 1929) | `ticketVisible` cuando el camino puro devuelve `null` | Subárbol por ids recorriendo `taquilla.grupo.banca` | Duplica la política pura |
| `cierreVisibleLegacy` (línea 1988) | `cierreVisible` cuando el camino puro devuelve `null` | Subárbol por ids recorriendo `taquilla.grupo.banca` | Duplica la política pura |

Superficie residual sin sufijo `Legacy` (mismo problema, otro nombre):

- `puedeGestionarBanca/Grupo/Agencia`: `puedeGestionar()` cae a ellos cuando
  `puedeGestionarEntidadPura` devuelve `null`. Incluye la autogestión de la
  banca sin operador «mientras dure el strangler».
- `UserPolicy`: `isWithinSubtreePorAmbito` y `bindingWithinScopePorAmbito`
  como fallback cuando `usuarioEnSubarbol`/`puedeCrearPara` devuelven `null`
  (el resto de `UserPolicy` ya es fail-closed con `?? false`).
- `User::masterCanAccessBanca()` / `masterBancaIds()`: todavía invocados desde
  el propio `AlcanceService` (en los legacy) y desde controladores
  (`AgenciaController`, `TaquillaController`, `GrupoController`,
  `CierreController`, `JuegoController`); hay un test de arquitectura que
  acota dónde pueden invocarse.

## Decisiones humanas bloqueantes (antes de codificar esas fases)

- **D1 — Agencia operando taquillas de su grupo.** Hoy un actor agencia puede
  operar (cerrar caja de) cualquier taquilla de su grupo, aunque sea de otro
  local, porque entre agentes del mismo grupo hay coordinación operativa.
  Opciones: (a) preservar la regla promoviéndola a `PoliticaAlcance` del
  kernel como caso explícito «agencia comparte grupo con la taquilla»;
  (b) eliminarla y que la agencia solo opere las taquillas de su local.
  Decide negocio; el código actual la documenta como deliberada.
- **D3 — Herencia de visibilidad de límites.** Hoy la agencia ve los límites
  de su grupo y de su banca, porque son los límites que efectivamente le
  aplican a sus taquillas por herencia de configuración. Opciones:
  (a) promover a la política pura como «el límite es visible si su nodo es
  ancestro del actor o está en su subárbol» (regla simétrica para todos los
  roles); (b) preservar solo el caso agencia→ancestros; (c) eliminar la
  herencia y ver solo el subárbol propio. Decide negocio.
- **D2 — Forma de denegación en listados.** `applyToAuditoria` ya responde
  vacío (`1 = 0`) para master sin alcance, pero `applyToCierres` aborta con
  mensaje cuando falta el vínculo. Para usuarios sin alcance hay que elegir
  una sola forma (vacío vs abortar con el mensaje existente) y aplicarla pareja.

## Fases de implementación

Cada fase es un commit/rama revisable con sus tests, en este orden. Regla de
trabajo por fase: primero tests en rojo que fijan el comportamiento nuevo
(fail-closed o regla promovida), después el cambio, después la suite de
alcance completa (`AlcanceServiceScopeTest`, `AlcancePoliciesTest`,
`AlcanceEntidadesTest`, `AlcanceEntidadesGestionTest`,
`AlcanceUsuariosSinOperadorTest`, `AlcanceJerarquicoUsuariosTest`,
`SuperAlcanceTest`, `ArquitecturaAlcanceTest`, `AmbitoDeUsuarioTest`) y el
kernel puro si se toca la política.

### Fase 0 — Caracterización (sin tocar producción)

- Matriz diferencial sobre escenarios sembrados: para cada método legacy,
  comparar la decisión del camino puro contra la del legacy en los casos en
  que hoy ambas pueden ejecutarse (mismo actor, mismo recurso), por rol.
- Registrar en este documento dónde divergen (las divergencias conocidas son
  D1 y D3; cualquier otra divergencia encontrada se clasifica antes de seguir).
- Tests de caracterización que fijan el comportamiento **actual** donde el
  legacy y el puro coinciden, para que las fases siguientes prueben con un
  cambio acotado de expectativas y nada más.

### Fase 1 — Listados: auditoría y usuarios

- `applyToAuditoriaLegacy` se elimina: master sin raíces puras ⇒ `1 = 0`,
  igual que ya ocurre cuando el pivot está vacío.
- `applyToUsuariosLegacy` se elimina: alcance `null`/vacío ⇒ denegación en la
  forma que fije D2. La rama taquilla-que-solo-se-ve-a-sí-misma desaparece del
  listado (la ficha propia por detalle sigue en `UserPolicy::view`).
- Tests: *master sin operador no ve auditoría*, *usuario sin operador no lista
  usuarios de ningún rol*, extendiendo `AlcanceUsuariosSinOperadorTest`.
- Riesgo: bajo. Ambos caminos ya deniegan en casi todas las ramas; el cambio
  observable es acotar también super/master/taquilla sin operador.

### Fase 2 — Visibilidad de apuestas, tickets y cierres

- `apuestaVisibleLegacy`, `ticketVisibleLegacy` y `cierreVisibleLegacy` se
  eliminan: `?? false` cuando el camino puro no resuelve.
- Predicado de equivalencia a verificar con la matriz de Fase 0: con el
  invariante «toda taquilla tiene agencia y su `grupo_id` es el grupo de esa
  agencia», el recorrido por columnas del legacy (`taquilla.grupo.banca…`) y
  el resuelto por nodos del camino puro deben dar el mismo resultado en todos
  los escenarios válidos.
- Riesgo: bajo; el camino puro ya es el primario y los legacy solo corren
  cuando algo no se puede resolver (que es exactamente lo que pasa a denegar).

### Fase 3 — Operar taquilla (depende de D1)

- Si D1 = preservar: test en rojo en el kernel puro de `PoliticaAlcance`
  (actor agencia y taquilla de su mismo grupo, de otro local ⇒ permitido;
  otro grupo ⇒ denegado), implementación del caso explícito en
  `puedeOperar`, y en `AlcanceService` la agencia deja de desviarse al legacy.
  Tests de feature equivalentes.
- Si D1 = eliminar: la agencia usa el camino puro como cualquier rol y los
  tests que fijan la operación entre locales del mismo grupo se retiran.
- En ambos casos `puedeOperarTaquillaLegacy` se elimina entero al cierre de
  la fase (el resto de roles ya está duplicado por la política pura).

### Fase 4 — Visibilidad de límites (depende de D3 y de la rama de payload)

- Se implementa primero la rama de payload de límites (referencia genérica
  `entidad_tipo`/`entidad_id`), porque cambia cómo se resuelve la entidad de
  un `JuegoLimite`.
- Según D3: si la herencia se preserva, test en rojo en el kernel
  (`visibilidad` con nodo ancestro del actor) e implementación; la visibilidad
  de grupo deja de depender de la columna `grupo_id` del límite y pasa a la
  cadena del nodo.
- `limiteVisibleLegacy` se elimina entero. Si negocio decide eliminar la
  herencia, la fase es solo fail-closed + retiro de tests que la fijan.

### Fase 5 — Barrido del strangler residual

- `puedeGestionarBanca/Grupo/Agencia` como fallback de `puedeGestionar()`:
  resultado `null` ⇒ `false`; se retiran los tres métodos y la autogestión de
  banca sin operador.
- `UserPolicy`: `isWithinSubtreePorAmbito` y `bindingWithinScopePorAmbito`
  dejan de invocarse; `null` ⇒ `false` en todos los call sites.
- `masterCanAccessBanca()` / `masterBancaIds()`: se audita cada caller fuera
  de `AlcanceService` y se lo rutea por un método público de alcance; los
  helpers del modelo se retiran cuando no quede ningún caller, y
  `ArquitecturaAlcanceTest` se actualiza al nuevo contrato.

### Fase 6 — Poda y gates

- `grep -rn Legacy app/Support/Scope app/Policies --include='*.php'` sin
  resultados; `grep` de `masterCanAccessBanca` acotado a lo que el test de
  arquitectura permita.
- Matriz de roles/capacidades y documentación de alcance actualizadas con el
  comportamiento final de D1/D2/D3.
- Suite completa + kernel puro en verde; `migrate:fresh --seed` sin cambios
  (este frente no toca esquema; si Fase 4 termina en columnas legacy fuera de
  `juego_limites`, eso es una migración aparte en su propia rama).

## Fuera de alcance de este plan

- Los demás fallbacks legacy del sistema (payload de límites, espejos de
  premios, comandos históricos): cada uno tiene su frente y su rama.
- Cambios de comportamiento no listados en D1/D2/D3: cualquier divergencia
  nueva que aparezca en Fase 0 se documenta y se decide antes de tocar código.
