# Auditoría de cierre F3b — hallazgos y resolución

**Fecha:** 2026-12-10.
**Alcance:** diff `867232a...HEAD` de `feat/f3b-remaining`.
**Criterio:** A = alto (bloqueante), M = medio, D = deuda/documentación.

## Matriz de hallazgos

| ID | Sev. | Hallazgo | Resolución | Evidencia |
|---|---|---|---|---|
| A1 | A | Clave operativa sin auditoría ni motivo en update/reset/desactivar/validar | Acciones `clave_operativa.*`; `reason_code` obligatorio en mutaciones; auditoría fail-closed en la misma transacción; validación auditada (`validated`, `validation_failed`, `blocked`) | `ClaveOperativaController`, `ClaveOperativaApiTest`, `AuditActionTest` |
| A2 | A | `CierreService` aceptaba claves legacy de usuarios/ancestros | `validarClaveCierre` exige actor y deja de usar claves legacy de usuarios. **Superado por R7**: el cierre resuelve la clave del ancestro más cercano | `ClaveCierreTest`, `CierreCajaTest`, `AuditoriaCierreTest`, `DivergenciaRolTest` |
| A3 | A | Cascada B no alcanzaba overrides legacy (columnas de banca/grupo/taquilla) | `guardarLegacy()` valida contra el padre efectivo, sincroniza la tabla nueva, ajusta columnas legacy y aplica la cascada B | `EntidadConfiguracionApiTest` (cascada legacy, fila nueva y techo del master) |
| A4 | M | Anular venta no revertía el contador acumulado | `ContadorVentasService::revertir` + `ApuestaService::revertirContadores`, invocado por `TicketAnulacionService` | `ContadorVentasTest` (reversión por servicio y por anulación real) |
| A5 | M | Histórico no encontraba tickets anulados ni taquillas soft-deleted | `TicketController::show` con `withTrashed`; `Ticket::taquilla()` incluye soft-deleted; sin loads duplicados | `TicketHistoricoSoftDeletedTest` |
| A6 | M | Permisos retirados de comisiones no estaban en `RETIRED_PERMISSIONS` | `view_comisiones` y `manage_comisiones` agregados al retiro | `SyncPermissionsCommandTest`, `PermissionCatalogTest` |
| A7 | M | `created_by` concedía/negaba acceso en `UserPolicy` | La autorización sigue el árbol; `created_by` no concede ni niega | `UserPolicy`, `AlcanceService`, `AlcancePoliciesTest` (nota: `CreatedByTest` cubre solo la metadata `created_by`, no autorización) |
| A8 | M | `limite_tiempo` sin validar ni cascadear | Validación y cascada en `JuegoLimiteService`; controllers lo envían | `CascadaLimitesTest`, `JuegoLimiteServiceTest` |
| A9 | M | `limites_schema` mandaba solo en el panel; backend aceptaba columnas fijas | `validarClavesEsquema` fail-closed sobre columnas soportadas; el panel filtra con `CAMPOS_SOPORTADOS` | `TipoJuegoEsquemaTest`, `panel/src/utils/limites.ts` |
| A10 | M | Taquilla legacy sin `agencia_id` rompía la cadena de configuración/participación | El padre directo es el grupo; `hijosDe(Grupo)` incluye taquillas sin agencia | `ParticipacionTaquillaSinAgenciaTest` |
| A11 | D | Faltaban tests de clave, cascada, contador, histórico y schema | Tests nuevos y ampliados (ver tabla) | Suite completa |
| A12 | D | Docs de fase desactualizados (estado, conteos 36/34, matriz de auditoría) | `phase-3b.md`, `decisiones-tomadas.md`, `decisiones-pendientes.md`, `incidencias-suite-f3b.md` y este documento | — |
| A13 | D | Docblocks stale; `MaxVentasTotales` sin implementación; VOs del kernel sin uso; operadores runtime | Deuda documentada; no bloquea F3b (ver abajo) | — |

## A13 — deuda aceptada al cierre (resuelta 2026-12-15)

- `ParametroConfiguracion::MaxVentasTotales` **retirado** del catálogo del
  kernel en la remediación F3b (S10): el límite efectivo de ventas es
  `juego_limites.limite_maximo` por juego y moneda (contador A).
- Los VOs de `Lotto\Kernel\Juegos` (`TipoJuego`, `EsquemaLimites`,
  `CampoLimite`) se usan en la validación del schema; no quedan VOs sin uso.
- Docblocks y operadores runtime se revisan en la limpieza de F4.

## Auditoría independiente y remediación (2026-12-15)

Una auditoría read-only de `feat/f3b-remaining` @ `b031c72` encontró brechas
reales que la suite de 1924 tests no cubría (bypasses de `super_master` en
mutaciones, consulta de participación no-super sin escalar, herencia de
configuración no consumida en runtime, `null` de configuración tapando al
padre, PII en auditoría de perfil, schema fail-open sin tipo, `E2eSeeder` roto
por R7) y cobertura sobredeclarada (`SuperAlcanceTest` sin mutaciones,
`CreatedByTest` solo metadata, `EntidadConfiguracionApiTest` sin runtime).
Todo quedó corregido en `feat/f3b-fixes-auditoria` con tests de regresión
(tests de regresión descriptivos, ver `incidencias-suite-f3b.md` §10), detalle en `phase-3b.md` § Remediación de auditoría.

## Segunda pasada (2026-12-10) — hallazgos residuales

La verificación independiente del cierre detectó brechas adicionales que se
corrigieron antes de declarar F3b cerrada:

| ID | Sev. | Hallazgo | Resolución | Evidencia |
|---|---|---|---|---|
| R1 | Alto | La fachada `/usuarios/clave-cierre` seguía escribiendo `users.clave_cierre`, que el cierre ya no consulta (regresión funcional) | La fachada opera sobre la clave de la entidad del operador activo; migración de claves legacy de usuarios no-taquilla; motivo obligatorio y auditoría fail-closed. **Reajustado por R7**: la taquilla no configura clave | `ClaveCierreTest` (incluye re-cierre HTTP con la clave de la banca), `ClaveOperativaApiTest` |
| R2 | Alto | `PUT /limites/{juego}` usaba el `juego_id` del cuerpo para validar restrictividad y guardaba el juego de la ruta (bypass del techo) | Se rechaza un `juego_id` distinto y schema/restrictividad usan siempre el juego de la ruta | `TipoJuegoEsquemaTest::test_juego_id_del_cuerpo_no_puede_desviar_la_restrictividad` |
| R3 | Medio-alto | La escritura legacy de banca/grupo/taquilla no validaba contra el padre efectivo ni sincronizaba `configuraciones_entidad` (doble fuente de verdad) | `ConfiguracionEntidadService::guardarLegacy()` valida techo/piso/subconjunto contra la cadena, hace upsert de la fila nueva y aplica la cascada B. Se usa en altas y ediciones; los stores ya no validan contra columnas legacy | `EntidadConfiguracionApiTest` (edición legacy con fila nueva; alta de banca/grupo/taquilla por encima del padre; alta con fila nueva) |
| R4 | Medio | La reversión del contador no era simétrica: restaba aunque el límite no tuviera `limite_maximo` | `revertirContadores` solo revierte cuando el límite tenía máximo, igual que la venta | `ContadorVentasTest` (anulación de ticket multi-línea; límite sin máximo) |
| R5 | Medio | `manage_clave_cierre` no era el gate de la API de clave y no cubría grupo/agencia/taquilla | Rutas de mutación con `manage_clave_cierre`; matriz extendida a grupo/agencia. **Reajustado por R7**: taquilla sin el permiso y gestión self-only | `PermissionCatalogTest`, `ClaveOperativaApiTest` |
| R6 | Bajo | Faltaban tests de reset/rollback de clave, lockout, dominio puro, sync con permisos viejos y target movido; docs sobredeclaraban cobertura | Tests nuevos; matriz corregida; fechas y secciones de diseño actualizadas | Suite completa |
| R7 | Alto | La regla de cierre implementada por R1/R5 era la opuesta: taquilla con clave propia. El negocio exige que la taquilla use la clave de un ancestro y que nadie configure la de otra entidad | Taquilla sin clave ni gestión; cierre resuelve agencia → grupo → banca → master → super_master; auditoría con `taquilla_id` y `clave_entidad_tipo/id`; lockout por taquilla (423); fallo de clave auditado fail-closed; migración transaccional con upsert sobre fila inactiva del destino | `ResolutorClaveEfectivaTest`, `ClaveCierreTest`, `ClaveOperativaApiTest`, `AuditoriaCierreTest`, `MigrateTaquillaClavesTest` |

## Resultado

Los hallazgos A1–A13 y R1–R7 quedaron corregidos o documentados. La cobertura
declarada por hallazgo está en las tablas de arriba; suite completa y kernel
al cierre: ver [`incidencias-suite-f3b.md`](incidencias-suite-f3b.md).
