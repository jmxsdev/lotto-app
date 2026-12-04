# Fase 3 — Alcance puro

**Estado:** cerrada. 3.1a, 3.1b, 3.2, 3.3, 3.4a, 3.4b, 3.5a, 3.5b, 3.6 y 3.7 completos.
**Fecha:** 2026-12-04.
**Rama actual:** `feat/phase-3-cierre` (PR #124).
**Auditoría:** [`auditoria-fase-3.md`](auditoria-fase-3.md).

## Objetivo

Mover las reglas de visibilidad, gestión, operación y creación al kernel como
una política pura (`PoliticaAlcance`), dejando `AlcanceService` como fachada.
La fase es behavior-preserving: la app debe responder igual.

## Qué se entregó

### 3.1a — Nodos y cadena (#112)

- `TipoActor` (`Negocio` | `Sistema`).
- `NodoId` (nivel + id).
- `CadenaJerarquica`: camino desde `super_master` hasta el padre, sin
  duplicados y con orden validado.
- `NodoJerarquico`: solo `super_master` es raíz; el padre debe ser del nivel
  inmediato; `nivel()` derivado del id.

### 3.1b — Alcance y actor (#113)

- `Alcance`: `Global`, `Subarbol(raices efectivas)` o `Vacio`.
- `Decision`: `Permitido` o `Denegado(motivo)`.
- `Actor`: sistema sin rol/nivel/raíces; negocio con rol, nivel y raíces
  efectivas.
- `Alcance::para(Actor)`: global para sistema; subárbol de las raíces para
  negocio; vacío sin raíces.

### 3.2 — Política de alcance (#114)

- `Recurso`: nodo sobre el que se evalúa la visibilidad.
- `NodoJerarquico` acepta una `CadenaJerarquica` opcional; si se provee, debe
  terminar en el padre inmediato.
- `PoliticaAlcance` implementa:
  - `visibilidad(Actor, Recurso): Alcance`.
  - `puedeGestionar(Actor, NodoJerarquico): Decision`.
  - `puedeOperar(Actor, NodoJerarquico): Decision`.
  - `puedeCrear(Actor, Rol, NodoJerarquico): Decision`.

### 3.3 — Resolver de actor (#116)

- `ResolverActor` traduce un `User` Eloquent al `Actor` puro del kernel.
- La raíz efectiva es la entidad del operador activo: super_master, master,
  banca, grupo, agencia o taquilla.
- Sin operador o con operador inactivo: `Actor` sin raíces y alcance vacío.
- Un operador de nivel distinto al rol lanza una excepción descriptiva.
- `system_admin` se reconoce como `Actor::sistema`; su tabla y provisioning
  llegan en Fase 5e.
- Tests: 6/6, 47 assertions.

### 3.4a — Decisión de usuarios (#119)

- `ResolverNodo` traduce una entidad o el usuario que la opera a un
  `NodoJerarquico` con su cadena de ancestros.
- `AlcanceService::usuarioEnSubarbol()` usa `ResolverActor` +
  `PoliticaAlcance`; devuelve `null` cuando la cadena no se puede construir.
- `UserPolicy::canManageTarget()` delega en la política pura cuando hay nodo;
  mantiene rango estricto, `created_by` y el fallback legacy.
- Tests: `ResolverNodoTest` 5/5, 27 assertions; tests de usuarios 70/70;
  alcance/auditoría 41/41.

### 3.4b — Listado y creación/asignación (#120)

- `applyToUsuarios` usa `Alcance::para` y las raíces efectivas; si no hay
  raíces, cae al comportamiento legacy.
- `ResolverNodo::padreParaRol` resuelve el padre de un rol/vínculo.
- `UserPolicy::canCreate`/`canAssign` delegan en `PoliticaAlcance::puedeCrear`
  con fallback legacy.
- Sin operador activo no hay raíces efectivas: creación y asignación conservan
  el fallback legacy completo.
- Tests: `ResolverNodoTest` 8/8, 38 assertions; usuarios/alcance/auditoría
  103/103, 499 assertions; masters/entidades/políticas 20/20, 384 assertions;
  `AgenciaScopeTest` 23/23, 55 assertions.

### 3.5a — Gestión de entidades (#121)

- `AlcanceService::puedeGestionar` delega banca, grupo y agencia en
  `PoliticaAlcance::puedeGestionar` con fallback legacy; taquilla, límites y
  operación siguen legacy.
- `applyToBancas` acota el listado a la propia banca para el rol banca.
- H10: la política pura niega entidades de otro árbol, incluso a un
  super_master; los fixtures de entidades se alinean al árbol propio.
- Tests: `AlcanceEntidadesGestionTest` 8/8; entidades/API/auditoría
  155/155, 1,140 assertions.

### 3.5b — Autogestión segura de banca (#122)

- Cambio anunciado: una banca con operador activo gestiona su propia ficha.
  La API expone `view_bancas`/`manage_bancas` al rol banca, pero el controller
  limita la edición a contacto/configuración: `code`, `master_id` y `active` son
  inmutables; no crea, alterna ni elimina su banca.
- Tests: `BancaSelfUpdateTest` 6/6; entidades/API/auditoría/permisos
  189/189, 1,345 assertions; matriz de permisos de banca 26.

### 3.6 — Operación de recursos (#123)

- `ResolverNodo::paraRecurso` traduce apuesta, ticket y cierre al nodo de su
  taquilla; un límite usa su nivel más específico (taquilla → grupo → banca).
- `AlcanceService::visibilidadDeRecurso` usa `PoliticaAlcance::visibilidad` con
  fallback legacy.
- Apuesta y cierre delegan en la política pura. Ticket delega para
  taquilla/grupo/banca/master y conserva la paridad global de agencia y
  super_master.
- Límites: master y banca usan la política pura; agencia y grupo conservan la
  regla de herencia legacy (agencia ve el límite de su grupo o banca; grupo
  solo el de su grupo).
- `puedeOperarTaquilla` delega en `puedeOperar`; la agencia conserva la
  variante agencia→grupo.
- `bancasParaComisiones` usa la raíz master; super_master sigue sin filtro.
  `applyToAuditoria` usa la raíz master; super_master conserva el histórico
  global.
- Tests: `AlcanceRecursosContractTest` 6/6, 75 assertions; recursos/regresión
  187/187, 1,675 assertions.

### 3.7 — Cierre de la fase (#124)

- `AlcanceService::puedeCrearPara` centraliza la resolución del padre;
  `UserPolicy` ya no usa `ResolverNodo` directamente.
- `ArquitecturaAlcanceTest` verifica que `PoliticaAlcance` solo se use en la
  fachada y que `ResolverActor`/`ResolverNodo` no salgan de la capa de alcance.
- `AlcanceRecursosContractTest` (en `tests/Feature/Contract/`) fija el contrato
  de dos árboles para usuarios, entidades y recursos.
- Tests: suite ampliada de Fase 3 353/353, 2,382 assertions; kernel 74/74,
  162 assertions.

## Decisiones clave

| Tema | Decisión |
|---|---|
| Raíces de `Actor` | Raíces efectivas: el nodo propio del actor, mismo nivel que su rol. Un master usa su entidad master; una banca su banca; un super_master su super_master |
| Alcance | `Global` solo para el actor de sistema; negocio = subárbol de sus raíces; sin raíces = vacío |
| Visibilidad | Un recurso es visible si es una raíz o su cadena contiene una raíz |
| Gestionar/operar | Dentro del alcance y jerarquía del actor >= jerarquía del nodo |
| Crear | Padre en alcance, rol hijo del nivel del padre y jerarquía del actor >= al padre |
| `super_master` | Solo por provisioning; el actor de sistema puede, el HTTP lo rechaza aparte |
| Diferencia gestionar/operar | Comparten la regla de jerarquía por ahora; se separan al integrar cada recurso |

## Archivos

- `backend/packages/kernel/src/Identidad/Domain/TipoActor.php`
- `backend/packages/kernel/src/Jerarquia/Domain/NodoId.php`
- `backend/packages/kernel/src/Jerarquia/Domain/CadenaJerarquica.php`
- `backend/packages/kernel/src/Jerarquia/Domain/NodoJerarquico.php`
- `backend/packages/kernel/src/Jerarquia/Domain/Alcance.php`
- `backend/packages/kernel/src/Jerarquia/Domain/Decision.php`
- `backend/packages/kernel/src/Jerarquia/Domain/Actor.php`
- `backend/packages/kernel/src/Jerarquia/Domain/Recurso.php`
- `backend/packages/kernel/src/Jerarquia/Domain/PoliticaAlcance.php`
- Tests en `backend/packages/kernel/tests/Domain/`.

## Tests

- Kernel suite completa: **74/74, 162 assertions, 17 ms** (incluye el test de autogestión de #118).
- `PoliticaAlcanceTest`: **9/9, 32 assertions**.
- `ResolverActorTest`: **6/6, 47 assertions**.
- `ResolverNodoTest`: **8/8, 38 assertions**.
- Usuarios/alcance/auditoría: **103/103, 499 assertions**.
- Masters/entidades/políticas: **20/20, 384 assertions**.
- Entidades/API/auditoría (3.5a): **155/155, 1,140 assertions**.
- Entidades/API/auditoría/permisos (3.5b): **189/189, 1,345 assertions**.
- `AlcanceEntidadesGestionTest`: **8/8, 10 assertions**.
- `BancaSelfUpdateTest`: **6/6**.
- Recursos (3.6): **187/187, 1,675 assertions**.
- `AlcanceRecursosContractTest`: **6/6, 75 assertions**.
- Cierre (3.7): **353/353, 2,382 assertions**; kernel **74/74, 162 assertions**.
- `vendor/bin/pint --test` → passed.
- CI: la suite del kernel corre en `push` a `main`; no hay trigger de PR.

## Pendiente

Ninguno dentro de Fase 3. La migración de los scopes de listado y de los
adaptadores a `kernel-laravel` corresponde a Fase 4/6.

## Límites conocidos

- La integración de usuarios cubre single-target, listado y creación/asignación;
  la gestión de banca/grupo/agencia delega en la política pura; taquilla sigue
  legacy.
- Los listados de apuestas, tickets, cierres, límites, comisiones y auditoría
  siguen con sus scopes legacy; se moverán a `kernel-laravel` en Fase 4/6.
- Ticket conserva la paridad global de agencia y super_master; auditoría
  conserva el histórico global de super_master; los límites conservan la
  herencia legacy de agencia y grupo.
- `canCreate`/`canAssign` delegan para banca/grupo/agencia/taquilla; master y
  super_master siguen por la ruta legacy.
- `ResolverActor` y `ResolverNodo` son adaptadores de la app; en Fase 4/6 se
  mueven a `kernel-laravel` detrás de puertos.
- `puedeGestionar` y `puedeOperar` comparten regla; la diferencia se aplica al
  integrar cada recurso.
- H10: la política pura niega entidades y recursos de otro árbol, incluso
  entre super_masters; los tests usan árboles dentro del actor.
- El fallback sin operador se retira cuando Fase 4 complete el vínculo
  operador→entidad.
- La suite completa de la app no se corrió; el cierre usó la suite ampliada de
  Fase 3 (353 tests) y la suite del kernel (74 tests).
- La política pura requiere que el resolver provea la cadena de ancestros para
  nodos que no son raíz.

## Siguiente

Fase 4: mover `ResolverActor`/`ResolverNodo` a `kernel-laravel` y migrar los
scopes de listado.
