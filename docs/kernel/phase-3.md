# Fase 3 — Alcance puro

**Estado:** cierre en curso. Parche de auditoría local; no abrir F3b hasta merge y suite completa.
**Fecha:** 2026-12-07.
**Rama actual:** `feat/phase-3-auditoria-fixes`.
**Auditoría:** [`auditoria-fase-3.md`](auditoria-fase-3.md).

## Corte de fases

| Fase | Alcance |
|---|---|
| **F3 — cierre** | Parche de auditoría (D-01, banca self, H10, fixtures), suite completa, push/PR/merge y docs |
| **F3b — propuesto** | D-02 (super acotado), D-03 (tickets), D-04 (configuración), D-05 (panel), D-06 (auditoría por nivel), D-07 (permisos), D-11 (ficha), D-12 (clave), D-13 (participación) |
| **F4** | F2-01 (`master_id` NOT NULL), F2-a (borrado de operadores), F2-b (`POST master`) |

La suite completa se corre **al terminar el parche de F3 y antes de iniciar F3b**.
D-02/D-03/D-06 se proponen para F3b; si se consideran parte de F3, pasan a ser
bloqueantes de cierre.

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
  103/103, 499 assertions (rerun con el fix: 109/109, 720 assertions);
  masters/entidades/políticas 20/20, 384 assertions; `AgenciaScopeTest`
  23/23, 55 assertions.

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
- No elimina ramas legacy: la limpieza real queda en F4/6; este slice cierra
  contrato y arquitectura.

### Correcciones de auditoría (post-cierre)

- `usuarioEnSubarbol` usa `actorPuro`: sin operador devuelve null y
  `UserPolicy` cae al legacy para update/delete.
- `puedeGestionarBanca` legacy permite la banca propia por `banca_id`; la
  autogestión funciona también sin operador.
- `paraLimite` cae al grupo/banca si la taquilla no tiene cadena.
- `bancasParaComisiones` acumula todas las raíces master.
- `UserPolicy` inyecta `AlcanceService`; se elimina el service locator.
- Tests nuevos: actores sin operador, H10 de super_master, niveles de
  `PoliticaAlcance`, cadenas incompletas, nivel incoherente de `ResolverActor`,
  detalle de banca y auditoría master.
- Decisiones de negocio pendientes: `decisiones-pendientes.md` (D-01…D-09; D-10 fusionada en D-01).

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

- Kernel suite completa: **76/76, 166 assertions**.
- `PoliticaAlcanceTest`: **11/11, 36 assertions**.
- `ResolverActorTest`: **7/7** (incluye nivel incoherente).
- `ResolverNodoTest`: **12/12, 43 assertions** (incluye cadenas incompletas y límite).
- Usuarios/alcance/auditoría: **103/103, 499 assertions**; rerun con el fix: **109/109, 720 assertions**.
- Masters/entidades/políticas: **20/20, 384 assertions**.
- Entidades/API/auditoría (3.5a): **155/155, 1,140 assertions**.
- Entidades/API/auditoría/permisos (3.5b): **189/189, 1,345 assertions**.
- `AlcanceEntidadesGestionTest`: **11/11, 16 assertions**.
- `BancaSelfUpdateTest`: **8/8**.
- `AlcanceUsuariosSinOperadorTest`: **3/3, 9 assertions**.
- Recursos (3.6): **187/187, 1,675 assertions**.
- `AlcanceRecursosContractTest`: **7/7, 78 assertions**.
- Cierre (3.7): **353/353, 2,382 assertions**; kernel **76/76, 166 assertions**.
- Correcciones de auditoría: **48/48, 216 assertions**.
- `vendor/bin/pint --test` → passed.
- CI: la suite del kernel corre en `push` a `main`; no hay trigger de PR.

## Pendiente

Ninguno de implementación. La deuda declarada (created_by, visibilidad global
de super_master, ticket, campos de banca, panel, auditoría por rol, permisos,
CI y suite completa) vive en [`decisiones-pendientes.md`](decisiones-pendientes.md) (D-01…D-09; D-10 fusionada en D-01).

## Límites conocidos

- La integración de usuarios cubre single-target, listado y creación/asignación;
  la gestión de banca/grupo/agencia delega en la política pura; taquilla sigue
  legacy.
- Los listados de apuestas, tickets, cierres, límites, comisiones y auditoría
  siguen con sus scopes legacy; se moverán a `kernel-laravel` en Fase 4/6.
- Ticket conserva la paridad global de agencia y super_master; auditoría
  conserva el histórico global de super_master; los límites conservan la
  herencia legacy de agencia y grupo.
- `created_by` sigue autorizando en usuarios (D-01/D-10); la visibilidad de
  super_master sigue global en listados (D-02); ticket conserva su paridad
  (D-03); la ficha de banca y el panel tienen alcance por decidir (D-04/D-05);
  auditoría por rol y CI están en D-06/D-08; el re-seed de permisos en D-07.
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
  Fase 3 (353 tests) y el kernel (76 tests). El Paratest completo queda a cargo
  del usuario (D-09); el comando está en `decisiones-pendientes.md`.
- La política pura requiere que el resolver provea la cadena de ancestros para
  nodos que no son raíz.

## Siguiente

1. Cerrar F3: merge del parche de auditoría y suite completa.
2. Abrir F3b con D-02/D-03/D-04/D-05/D-06/D-07/D-11/D-12/D-13.
3. F4: identidad (F2-01/F2-a/F2-b) y `kernel-laravel`.
