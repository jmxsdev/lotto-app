# catalogo-permisos Specification

**Estado**: implementado (sincronizado con F3b-07, D-06, D-01 y la remediación F3b, 2026-12-15)

## Purpose

Catálogo de permisos por capability (34 permisos, guard `api`), matriz capability × rol (6 roles) como fuente única de asignación, seeder `RolesAndPermissionsSeeder` idempotente y bypass `Gate::before` para `super_master`. Los permisos se otorgan solo vía roles, nunca directamente a usuarios. El bypass cubre capabilities, no el scope de filas (D-02).

## Requirements

### Requirement: Catálogo por capability

El catálogo MUST tener **34 permisos** (guard `api`), sin permisos de comisiones. `manage_clave_cierre` existe para clave operativa.

| Dominio | Permisos |
|---|---|
| Usuarios | `view_users` `create_users` `edit_users` `delete_users` |
| Bancas | `view_bancas` `manage_bancas` |
| Grupos | `view_grupos` `manage_grupos` |
| Agencias | `view_agencias` `manage_agencias` |
| Taquillas | `view_taquillas` `manage_taquillas` |
| Juegos | `view_juegos` `manage_juegos` |
| Resultados | `view_resultados` `manage_resultados` |
| Apuestas | `view_apuestas` `create_apuesta` `delete_apuesta` |
| Pagos | `view_pagos` `create_pago` |
| Cierres | `view_cierre` `create_cierre` |
| Límites | `view_limites` `manage_limites` |
| Exchange rates | `view_exchange_rates` `manage_exchange_rates` |
| Reportes | `view_reports` |
| Logs | `view_logs` |
| Auditoría | `view_audit` `export_audit` |
| Releases | `download_release` |
| Clave operativa | `manage_clave_cierre` |
| Configuración | `manage_config` |

Permisos retirados (el seeder los elimina): `manage_users`, `manage_apuestas`, `view_comisiones`, `manage_comisiones`.

#### Scenario: Permisos muertos ausentes

- GIVEN el seeder ejecutado
- WHEN se inspeccionan `permissions` con guard `api`
- THEN hay 34 filas y no existen `manage_users`, `manage_apuestas`, `view_comisiones` ni `manage_comisiones`

### Requirement: Matriz capability × rol

La matriz MUST ser la fuente única del seeder (`PerfilLoteria`). `super_master` queda fuera de la matriz (bypass de capability), con scope acotado a su árbol (D-02).

| Dominio | master | banca | grupo | agencia | taquilla |
|---|---|---|---|---|---|
| Usuarios | v,c,e,d | v,c,e,d | v,c,e,d | v,c,e,d | v |
| Bancas | v,m | v,m | — | — | — |
| Grupos | v,m | v,m | — | — | — |
| Agencias | v,m | v,m | v,m | v,m* | — |
| Taquillas | v,m | v,m | v,m | v,m | — |
| Juegos | v,m | v | v | v | v |
| Resultados | v,m | v | v | v | v |
| Apuestas | v,c,d | v,c,d | v,c,d | v,d | v,c,d |
| Pagos | v,c | v,c | v,c | — | v,c |
| Cierres | v,c | v,c | v,c | v,c | v,c |
| Límites | v,m | v,m | v,m | v,m | — |
| Exchange rates | v,m | — | — | — | — |
| Reportes | v | v | v | v | v |
| Logs | v | — | — | — | — |
| Auditoría | v,e | v,e | v,e | v,e | v,e |
| Releases | v | v | v | v | v |
| Clave operativa | m | m | m | m | — |
| Configuración | m | — | — | — | — |

Conteos por rol: master **34**, banca **28**, grupo **24**, agencia **21**, taquilla **14**, super_master **0**.

`*` `agencia` recibe `manage_agencias` para editar su propia ficha; `store`, `toggle` y `destroy` siguen bloqueados para ese rol. `agencia` también recibe `manage_limites` (gestiona límites de su nodo y de sus taquillas; R4).

#### Scenario: Conteos exactos

- GIVEN el seeder ejecutado
- WHEN se cuentan permisos por rol
- THEN master 34, banca 28, grupo 24, agencia 21, taquilla 14, super_master 0

### Requirement: Auditoría para los seis roles (D-06)

`view_audit` y `export_audit` MUST asignarse a master, banca, grupo, agencia y taquilla (super_master por bypass). El alcance de lectura/export lo acota `AlcanceService::applyToAuditoria` por nivel: super_master su árbol más eventos globales; master sus bancas; banca/grupo/agencia/taquilla su columna denormalizada.

#### Scenario: Lectura por nivel

- GIVEN usuarios de los seis roles
- WHEN consultan `/audit-events`
- THEN los seis acceden y cada uno ve solo su scope

#### Scenario: Sin permiso 403

- GIVEN un usuario sin `view_audit`
- WHEN consulta `/audit-events`
- THEN recibe 403

### Requirement: Tickets y pagos

`/tickets*` (GET) MUST usar `view_apuestas` y admitir a los seis roles con filtro por árbol (`AlcanceService::TICKETS`); el alta/anulación (`POST`/`DELETE /tickets`) MUST usar `create_apuesta` (agencia fuera). `agencia` MUST NOT recibir `view_pagos` ni `create_pago`.

#### Scenario: Agencia lee tickets de su ámbito

- GIVEN un usuario agencia
- WHEN consulta `GET /tickets`
- THEN pasa `view_apuestas` y ve solo tickets de su árbol

#### Scenario: Agencia no crea tickets ni pagos

- GIVEN un usuario agencia
- WHEN intenta `POST /tickets` o `/pagos`
- THEN recibe 403

### Requirement: Bypass de super_master acotado a capabilities

`Gate::before` MUST autorizar a `super_master` cualquier permission del catálogo, sin depender de permisos asignados. El bypass MUST NOT ampliar el scope de filas: el super_master sin operador activo queda fail-closed y con operador ve solo su árbol (D-02).

#### Scenario: Permission concedido por bypass

- GIVEN un super_master sin permisos de matriz
- WHEN accede a una ruta con `permission:`
- THEN el gate autoriza

#### Scenario: Scope no ampliado

- GIVEN un super_master con operador en su árbol
- WHEN lista bancas
- THEN ve solo las bancas de su árbol

### Requirement: Seeder idempotente

`RolesAndPermissionsSeeder` MUST ser idempotente: `firstOrCreate` del catálogo, eliminación de `RETIRED_PERMISSIONS` (incluidas `view_comisiones` y `manage_comisiones`), `syncPermissions` de la matriz por rol y `forgetCachedPermissions()`. `permissions:sync` proviene el seeder y es idempotente.

#### Scenario: Re-ejecución segura

- GIVEN el seeder ya ejecutado
- WHEN se re-ejecuta
- THEN no duplica permisos/roles y refresca la caché de Spatie
