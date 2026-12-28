# Diseño — Alcance sin fallbacks legacy

Estado: **implementado en la rama `limpieza/alcance-sin-fallbacks`** (apilada
sobre `limpieza/taquilla-con-agencia`), con las decisiones D1–D4 y D6 cerradas
bajo el criterio «la agencia como nodo» (sección de cierre más abajo). Quedan
fuera de esa rama, por diseño: D5 (retirar las columnas legacy de
`juego_limites` en migración propia, tras auditar consumidores). En la misma
rama se retiró además por completo el helper `masterCanAccessBanca()` del
modelo de usuario (reemplazado por `AlcanceService::puedeAccederABanca()`,
resuelto por nodo y política pura) junto con el código muerto que en
`JuegoController` aún leía esas columnas y las claves legacy del snapshot de
respuesta; el listado de cierres conserva su denegación con mensaje ante
vínculo faltante, como estaba. En ese mismo commit residual, los helpers de
ids/scope de master que vivían en `User` (`masterBancaIds`, las tres closures
de scope y el accesor `master_entity_id`) se movieron a `AlcanceService`
(`bancasDeMaster`/`masterIdDe` desde las raíces del actor puro); la relación
`bancas()` permanece en el modelo porque `UserController` la carga con
eager-load. La limpieza de payload de límites (referencia
genérica) sigue siendo un frente previo en el orden de ramas, pero la
visibilidad de límites ya no depende de ese payload: se resuelve por el nodo
de la entidad del límite.
Este documento es el diseño de implementación del frente «alcance sin fallbacks»:
qué métodos legacy existían, qué hacía cada uno cuando se lo invocaba, cómo se
clasificó (dato imposible vs regla de negocio real) y en qué fases se retiró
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

## Criterio rector para cerrar las decisiones: la agencia como nodo más

Criterio de dirección (2026-12-28): **la agencia se trata como un nodo más
bajo las reglas jerárquicas ya definidas en el kernel, sin reglas especiales
por rol**. En términos de `PoliticaAlcance`, un actor agencia tiene como
única raíz su propio nodo `Agencia#id`, y `enAlcance(nodo)` es verdadero solo
si el nodo *es* ese id o si la cadena de ancestros del nodo *contiene* ese
id. En consecuencia, para cualquier actor agencia se cumple siempre:

- ve, gestiona y opera **su propio nodo y su subárbol** (sus taquillas);
- **no** ve ni opera nodos de sus ancestros (grupo, banca, master,
  super_master);
- **no** ve ni opera nodos de subárboles hermanos (taquillas de otras
  agencias de su mismo grupo);
- nada de lo anterior depende del rol del actor más allá de cuál es su raíz:
  la misma regla rige para grupo, banca y master con su propia raíz.

Con ese criterio, el desarrollo de cada decisión es el siguiente.

### D1 — Operar taquillas: la regla agencia→grupo se elimina

Hoy `puedeOperarTaquilla` desvía al rol agencia directo al legacy, que le
permite operar cualquier taquilla cuyo grupo contenga a su agencia, es
decir, también taquillas de otros locales del mismo grupo. Es la única regla
de alcance que no se deduce del subárbol.

- **Opción preservar** (excepción agencia→grupo en el kernel): rompe el
  criterio de nodo único; `PoliticaAlcance` necesitaría una regla
  «comparte grupo con el actor» que ningún otro rol tiene, y cada auditoría
  futura tendría que razonar dos modelos de alcance.
- **Opción eliminar (recomendada bajo el criterio):** la agencia opera solo
  las taquillas de su propio local. La cobertura entre locales no se pierde
  como capacidad del sistema: pasa a quien sí está por encima en la jerarquía
  (el actor grupo opera todo su subárbol, y banca/master/super_master lo
  suyo). Si hoy un usuario agencia cubre locales hermanos, su operador debe
  reasignarse al nivel grupo antes de retirar la regla.
- **Tests que lo fijan:** agencia opera su taquilla (sí), agencia no opera la
  taquilla de otra agencia del mismo grupo (no), grupo opera ambas (sí),
  actor sin operador no opera ninguna (no).

### D3 — Visibilidad de límites: sin herencia hacia ancestros

Hoy la agencia ve los límites de su grupo y de su banca porque esos límites
le *aplican* por herencia de configuración. Hay que separar dos conceptos
que el legacy mezcla:

- **Aplicabilidad**: qué límites rigen una venta. No cambia: la evaluación de
  límites de una taquilla sigue resolviendo su cadena completa
  (taquilla → agencia → grupo → banca…) decida quien decida verlos.
- **Visibilidad**: qué filas de límite puede ver un actor. Bajo el criterio
  de nodo, la agencia ve los límites cuyo nodo está en su subárbol: los de su
  propia agencia y los de sus taquillas. No ve las filas de grupo/banca/master.

Consecuencias a confirmar con negocio/panel:

- El panel de la agencia deja de listar límites de ancestros. Si la operación
  necesita mostrarlos, la vía compatible con el criterio es mostrar el
  **valor efectivo** ya resuelto para sus taquillas (dato derivado de la
  evaluación), no importar la visibilidad de la fila ancestro.
- El grupo, bajo la regla pura, ve los límites de todo su subárbol (grupo,
  agencias y taquillas), que es lo que el legacy ya lograba vía la columna
  `grupo_id` del límite; al pasar a nodos esa columna deja de ser necesaria
  para alcance (ver D5).

Rechazar la alternativa simétrica («visible si el nodo es ancestro **o**
descendiente del actor»): convertiría la visibilidad en «ver hacia arriba» y
rompería la semántica de subárbol para todos los demás recursos.

### D2 — Forma única de denegación en listados

Hoy conviven tres formas: vacío (`1 = 0`, auditoría de master), abortar con
mensaje (`applyToCierres` y ramas legacy de usuarios sin vínculo), y lista
parcial por rol (rama taquilla-solo-sí-misma). Propuesta bajo el criterio:

- Actor con rol válido pero **sin raíces** (sin operador activo): todo
  listado responde **vacío**. Es la semántica natural de `Alcance::vacio()`
  ya usada por la política pura y por `entidadesVisibles` ante rol sin árbol.
- Actor con **rol fuera de catálogo**: se conserva el aborto con el mensaje
  existente (`denegar`), porque es un error de configuración, no de alcance.
- Decisiones sobre un recurso puntual: `false`, sin excepción (la
  autolectura de la ficha propia en `UserPolicy` es de detalle, no de listado,
  y se conserva).

Costo a aceptar: un listado vacío por falta de operador deja de diagnosticar
en pantalla el motivo (antes 403 con texto). Mitigación: el login sin
operador activo ya está previsto como gate predeploy, así que en producción
este caso debería ser inalcanzable y quedar solo como defensa en profundidad.
Tests: todo `applyTo*` con actor sin operador ⇒ cero filas; los tests que hoy
esperan el mensaje de aborto por vínculo faltante se actualizan a esa forma.

### D4 — `ResolverNodo::paraLimite`: eliminar la caminata por ancestros

El fallback que sube taquilla→agencia→grupo→banca→master buscando el primer
nodo representable es una regla de resiliencia, no un legacy de taquilla sin
agencia. Bajo el criterio de nodo estricto, un recurso cuya cadena está
incompleta **no tiene nodo** y por tanto no es visible ni gestionable por
nadie (salvo las excepciones de sistema ya existentes): la caminata puede
devolver, por ejemplo, el nodo master para un límite de taquilla cuya banca
no tiene master, y eso filtra un recurso que debería estar en denegación.
Propuesta: eliminar la caminata en la Fase 4 (junto con la visibilidad de
límites) quedando `paraLimite` como resolución directa del nodo de la
entidad del límite o `null`. Efecto práctico: con los invariantes de cadena
completa en el alta (banca con master, taquilla con agencia), el caso
degradado solo puede aparecer por datos corruptos, y denegar es lo correcto.

### D5 — Columnas legacy de `juego_limites` (decisión de corte, no de alcance)

`limiteVisibleLegacy` lee `banca_id`, `grupo_id`, `taquilla_id` y
`super_master_id` de la propia fila del límite además de `entidad_tipo/id`.
Cuando la rama de payload genérico sustituya la referencia, esas columnas
quedan como proyección redundante. Decisión a cerrar en la Fase 4: primero
dejar de leerlas en alcance (todo pasa por el nodo de la entidad), después
auditar el resto de consumidores (reportes, servicios de límites) y recién
entonces retirar las columnas en una migración de su propia rama. No se
mezcla con este frente para no agrandar el diff de seguridad con un cambio
de esquema.

### D6 — Autogestión sin operador y fallbacks por ámbito en `UserPolicy`

Sin operador activo no hay nodo ni raíces; bajo el criterio eso ⇒ no
gestionar nada vía HTTP, incluidos los fallbacks `puedeGestionarBanca`
(autogestión de la ficha de banca «mientras dure el strangler») e
`isWithinSubtreePorAmbito`/`bindingWithinScopePorAmbito` de `UserPolicy`. Lo
único que sobrevive es la ficha propia: `view` permite leer el usuario
propio y `update` la autoedición salvo rol taquilla, tal como ya está en la
policy. El alta ya crea el operador activo junto con el usuario, así que el
impacto operativo esperado es nulo; la Fase 0 debe confirmar que no existe
camino de alta sin operador (seeders, provisioning, imports) que quedaría
sin autogestión.

### Nota verificada (sin decisión): el alcance de master no se achica ni se agranda

`User::masterBancaIds()` se resuelve a través del operador activo
(`operadores.entidad_tipo = 'master'` → `bancas.master_id`), es decir, es la
misma fuente que las raíces del actor puro. Retirar `applyToAuditoriaLegacy`
no cambia el conjunto de bancas visibles de un master con operador, y sin
operador ambos caminos ya dan vacío. La Fase 1 es, en ese método, poda pura.

### Checklist para dar por definido el plan

1. Confirmar D1 con su consecuencia operativa: la cobertura entre locales del
   mismo grupo pasa al actor grupo; reasignar operadores agencia que hoy
   cubren locales hermanos.
2. Confirmar D3 con su consecuencia de panel: la agencia no lista límites de
   grupo/banca; si se necesitan visibles, se muestra el valor efectivo de sus
   taquillas, no la fila ancestro.
3. Confirmar D2: listados vacíos ante actor sin raíces; aborto solo ante rol
   fuera de catálogo.
4. Confirmar D4: sin caminata por ancestros; cadena incompleta ⇒ sin nodo.
5. Confirmar D5: las columnas legacy de `juego_limites` se retiran en rama y
   migración aparte, después de auditar consumidores.
6. Confirmar D6: sin autogestión de negocio sin operador; se conserva solo
   la ficha propia según la matriz ya vigente.

## Fuera de alcance de este plan

- Los demás fallbacks legacy del sistema (payload de límites, espejos de
  premios, comandos históricos): cada uno tiene su frente y su rama.
- Cambios de comportamiento no listados en D1/D2/D3: cualquier divergencia
  nueva que aparezca en Fase 0 se documenta y se decide antes de tocar código.
