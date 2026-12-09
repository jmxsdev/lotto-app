# Mini-diseño F3b-01/02/03 — alcance de super, tickets y auditoría

**Estado:** cerrado (2026-12-08).
**Slices:** F3b-01 (D-02), F3b-02 (D-03), F3b-03 (D-06).
**Base:** F3 cerrada en la cadena (#124/#125); `AlcanceService` centraliza el
alcance y `PoliticaAlcance` ya decide por árbol.

## Principios comunes

- El kernel ya implementa la regla: `PoliticaAlcance` decide con
  `Actor.raices` y la cadena del nodo. El único principal global es
  `system_admin` (`Actor::sistema`); ningún rol de negocio lo es.
- `super_master` es una raíz más: su alcance es el subárbol
  `SuperMaster → Master → Banca → Grupo → Agencia → Taquilla`.
- Sin operador activo no hay raíces: alcance vacío y fail-closed. No se
  conserva un bypass “por si acaso”.
- El `Gate::before` de permisos se conserva: es una capacidad de producto,
  no un alcance de datos. `super_master` sigue pudiendo llamar los endpoints
  de su matriz; lo que cambia es qué filas ve y gestiona.
- D-01 (`created_by` como metadata) sigue pendiente y no se implementa en
  estos slices. El residual se documenta en F3b-01.

## F3b-01 — D-02: super_master acotado a su árbol

### Regla

1. La visibilidad y la gestión del super se resuelven por la cadena actual.
   Un super ve/gestiona solo entidades cuyo ancestro `super_master_id` sea el
   suyo.
2. Un super sin operador activo no ve nada (fail-closed), igual que un master
   sin bancas.
3. `created_by` no concede acceso (D-01, pendiente); F3b-01 no lo elimina para
   no mezclar decisiones, pero tampoco lo usa como atajo del super.
4. `Gate::before` se mantiene: sin él, el super no tendría filas de permisos y
   no podría operar su propio panel.

### Cambios

| Archivo | Cambio |
|---|---|
| `app/Policies/UserPolicy.php` | Quitar los cinco `isSuperMaster()` tempranos de `view`, `update`, `delete`, `canCreate` y `bindingWithinScopeLegacy`. El super cae en `canManageTarget`/`canCreate`/`canAssign`, que ya comparan rango y subárbol. |
| `app/Policies/UserPolicy.php` | `isWithinSubtreeLegacy` y `bindingWithinScopeLegacy` ganan una rama `super_master`: el target pertenece al árbol si su banca (o su operador master) cuelga del super. Sin rama, el fallback legacy deniega. |
| `app/Support/Scope/AlcanceService.php` | `applyToBancas`: super → `whereHas('master', super_master_id)`. |
| `app/Support/Scope/AlcanceService.php` | `applyToGrupos`, `applyToAgencias`, `applyToTaquillas`: super → filtro por cadena (`banca.master`, `grupo.banca.master`). |
| `app/Support/Scope/AlcanceService.php` | `applyToApuestas`, `applyToTickets`, `applyToCierres`: super → `whereHas('taquilla.grupo.banca.master', super_master_id)`. |
| `app/Support/Scope/AlcanceService.php` | `applyToLimites`: super → `whereHas('banca.master', super_master_id)`. |
| `app/Support/Scope/AlcanceService.php` | `applyToUsuarios` (raíz pura `Nivel::SuperMaster`): usuarios con vínculo en el árbol, usuarios master con operador en el árbol y el propio super; nunca `1=1`. El fallback legacy replica la misma regla. |
| `app/Support/Scope/AlcanceService.php` | `bancaVisible`, `grupoVisible`, `agenciaVisible`, `taquillaVisible`, `ticketVisible`, `cierreVisibleLegacy`, `apuestaVisibleLegacy`, `limiteVisibleLegacy`: super → cadena actual, no `true`. |
| `app/Support/Scope/AlcanceService.php` | `puedeGestionarBanca/Grupo/Agencia/Taquilla` y `puedeOperarTaquillaLegacy`: super → cadena actual. |
| `app/Support/Scope/AlcanceService.php` | `entidadesVisibles` e `idsPorTipo`: super → ids de su árbol. |
| `app/Support/Scope/AlcanceService.php` | `bancasParaComisiones`: super → ids de sus bancas (nunca `null` global). |
| `app/Support/Scope/AlcanceService.php` | `applyToAuditoria`: super → eventos de sus bancas (D-06). |
| `AgenciaController`, `GrupoController`, `TaquillaController`, `CierreController`, `JuegoController` | Reemplazar los `hasRole('super_master') → return` por `puedeGestionar`/`alcanceDeEntidad`/`puedeOperarTaquilla`; el super deja de saltarse la cadena. |
| `MasterController@index` | Super → masters de su entidad; sin operador → lista vacía. |

### Tests

- Nuevo `SuperAlcanceTest` con dos árboles completos (super A y super B):
  listados de bancas/grupos/agencias/taquillas, detalle 403, usuarios,
  apuestas/tickets/cierres/límites, comisiones y auditoría.
- `SuperBancaScopeTest::test_super_master_sigue_viendo_todo` se reemplaza por
  “super ve solo su árbol”; se conserva el caso de un solo super con todo el
  seed.
- `HierarchyScopeContractTest`, `AlcanceRecursosContractTest`,
  `TicketMasterScopeTest` y `AuditoriaLecturaTest` actualizan sus expectativas
  globales.
- Fixtures: helper `superEntityFor(User)` en `TestCase` (crea `SuperMaster` +
  `Operador`) y `BancaFactory::forSuper()` para colgar bancas de un super
  concreto.

### Residual

- D-01: `created_by` sigue concediendo gestión en `UserPolicy` y en los
  fallbacks de usuarios. Es una decisión aparte; F3b-01 no la mezcla.
- Los tests que usan un super sin operador pasan a fail-closed; se actualizan
  para crear el operador cuando el caso lo necesite.

### Ajustes surgidos al implementar

1. **Controladores fuera de `AlcanceService`.** La revisión encontró bypasses
   `hasRole('super_master') → return` en `AgenciaController`,
   `GrupoController`, `TaquillaController`, `CierreController`,
   `JuegoController` y `MasterController`. D-02 no se cumple si el super puede
   gestionar una entidad fuera de su árbol aunque el listado esté filtrado, así
   que el slice los reemplaza por las decisiones del servicio.
2. **Tickets comparten el contrato antes de F3b-02.** `TICKETS` incorpora
   `agencia` y `super_master` en F3b-01 para que `ticketVisible` no convierta a
   la agencia en “sin acceso” durante el slice intermedio. F3b-02 conserva el
   cambio de gates HTTP y la cobertura de `TicketController`.
3. **Fixtures de dos árboles.** El helper `TestCase::superEntityFor()` crea
   `SuperMaster` + `Operador` para los tests que necesitan un super con árbol;
   `masterEntityFor()` sigue usando el primer `SuperMaster` para que los
   fixtures existentes cuelguen del super sembrado.
4. **`Alcance::para` ya era correcto.** No se tocó el kernel: la regla de
   subárbol ya existía; el trabajo fue alinear la app (policies, servicio,
   controladores y tests).
5. **Historial con taquillas soft-deleted.** Los filtros de super para
   apuestas, tickets y cierres usan `whereHas('taquilla', withTrashed())`;
   sin eso, la cascada de borrado de un local rompía los reportes históricos
   (ventas por máquina/local y relación de tickets). Las entidades de
   catálogo (bancas, grupos, agencias, taquillas) sí excluyen las borradas.
6. **`POST /users role=master`.** Sin un binding de árbol, D-02 no puede
   autorizar el alta: el endpoint queda 403 hasta que F4 cree la entidad
   `masters` y su operador. Coincide con F2-b y se documenta en los tests del
   panel de masters.
7. **Fixture por defecto de `MasterFactory`.** Los tests que crean un super
   con `superEntityFor()` dejan ese super como destino de los masters sin
   `super_master_id` explícito; el helper se resetea en cada `setUp` y no
   afecta a producción ni a tests que no crean un super.

## F3b-02 — D-03: tickets siguen el árbol actual

### Regla

1. `TICKETS` incluye `agencia` y `super_master`; `sinRol` se deniega.
2. `applyToTickets` filtra agencia por `taquilla.agencia_id` y super por la
   cadena `taquilla.grupo.banca.master.super_master_id`.
3. `ticketVisible` usa la misma regla; sin rol devuelve `false`.
4. `TicketController::show` conserva el fail-closed de `autorizarScope` y la
   decisión fina de `alcanceDeEntidad`.

### Rutas

| Ruta | Gate actual | Gate nuevo | Motivo |
|---|---|---|---|
| `GET /tickets` | `create_apuesta` | `view_apuestas` | Agencia puede leer su árbol. |
| `GET /tickets/{ticket}` | `create_apuesta` | `view_apuestas` | Igual. |
| `GET /tickets/ganadores` | `create_apuesta` | `view_apuestas` | Igual. |
| `POST /tickets` | `create_apuesta` | `create_apuesta` | Agencia sigue sin alta. |
| `DELETE /tickets/{ticket}` | `create_apuesta` | `create_apuesta` | Anulación fuera del alcance de D-03; no se amplía. |

### Cambios

| Archivo | Cambio |
|---|---|
| `AlcanceService::TICKETS` | Agregar `Agencia` y `SuperMaster`. |
| `AlcanceService::applyToTickets` | Ramas agencia/super; `default` → `denegar('No autorizado.')`. |
| `AlcanceService::ticketVisible` | `$rol === null` → `false`; ramas legacy agencia/super. |
| `routes/api.php` | Separar los GET de tickets a `permission:view_apuestas`. |
| `TicketController` | Docblock de `autorizarScope` y paridad de `show`. |

### Tests

- `TicketsAuthorizationTest`: agencia lee solo su agencia; sin rol 403; las
  rutas de escritura siguen 403 para agencia.
- `TicketMasterScopeTest`: super ve solo su árbol.
- `AlcanceRecursosContractTest`: agencia/super dejan de ser “sin filtro”;
  `sinRol` deja de ser visible.

## F3b-03 — D-06: auditoría por nivel

### Regla

1. `AUDITORIA` incluye los seis roles.
2. Cada nivel filtra por su columna denormalizada:
   - super: `banca_id` de sus bancas **o** `banca_id IS NULL` (eventos
     globales de provisioning/configuración, que afectan a todo árbol);
   - master: `banca_id` de sus bancas, sin globales (contrato actual);
   - banca: `banca_id = actor.banca_id`;
   - grupo: `grupo_id = actor.grupo_id`;
   - agencia: `agencia_id = actor.agencia_id`;
   - taquilla: `taquilla_id = actor.taquilla_id`.
3. Vínculo faltante: colección vacía, no 403 (mismo criterio que master sin
   bancas).
4. La exportación CSV hereda el mismo scope porque usa el mismo query.

### Permisos

`view_audit` y `export_audit` se agregan a `banca`, `grupo`, `agencia` y
`taquilla` en `PerfilLoteria::MATRIZ`. El seeder es la fuente y
`permissions:sync` (F3b-07) los propaga. No se crean permisos nuevos.

### Índices

Migración aditiva con `(grupo_id, occurred_at)`, `(agencia_id, occurred_at)` y
`(taquilla_id, occurred_at)`; el índice de `banca_id` ya existe.

### Cambios

| Archivo | Cambio |
|---|---|
| `AlcanceService::AUDITORIA` | Seis roles. |
| `AlcanceService::applyToAuditoria` | Ramas por nivel y super acotado; fallback legacy alineado. |
| `Producto/PerfilLoteria.php` | Matriz de auditoría por nivel. |
| Migración `audit_events` | Índices por grupo/agencia/taquilla. |
| `AuditEventController` | Docblock de autorización. |

### Tests

- `AuditoriaLecturaTest`: super ve su árbol + globales; master igual que hoy;
  banca/grupo/agencia/taquilla ven solo su nivel; sin vínculo → vacío.
- `AuditoriaExportTest`: mismo scope en CSV.
- `PermissionCatalogTest`: conteos de la matriz actualizados.
- `rolesSinAcceso` se reduce a usuarios sin rol.

## Orden de implementación y PRs

1. **F3b-01** (D-02) → rama `feat/f3b-01-super-alcance`, PR sobre
   `feat/f3b-plan`.
2. **F3b-02** (D-03) → rama `feat/f3b-02-tickets-alcance`, PR sobre
   `feat/f3b-01-super-alcance` (comparte `AlcanceService`).
3. **F3b-03** (D-06) → rama `feat/f3b-03-auditoria-nivel`, PR sobre
   `feat/f3b-02-tickets-alcance`.

Los tres slices tocan `AlcanceService`; el orden evita conflictos y permite
revisar cada decisión por separado. La suite completa se corre al cierre de
F3b, como está acordado.

## Riesgos

- **Migración de fixtures:** varios tests usan un super sin operador y
  esperan alcance global. Se actualizan con el helper de super; el cambio es
  mecánico pero amplio.
- **Eventos globales de auditoría:** se mantienen visibles para super porque
  afectan a todo árbol; si el producto decide lo contrario, se ajusta solo la
  rama super.
- **D-01 pendiente:** el grant por `created_by` sigue vivo para todos los
  roles; no invalida D-02, pero debe cerrarse antes de considerar terminado el
  modelo de autorización.
