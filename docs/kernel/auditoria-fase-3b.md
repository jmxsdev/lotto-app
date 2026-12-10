# Auditoría de cierre F3b — hallazgos y resolución

**Fecha:** 2026-12-10.
**Alcance:** diff `867232a...HEAD` de `feat/f3b-remaining`.
**Criterio:** A = alto (bloqueante), M = medio, D = deuda/documentación.

## Matriz de hallazgos

| ID | Sev. | Hallazgo | Resolución | Evidencia |
|---|---|---|---|---|
| A1 | A | Clave operativa sin auditoría ni motivo en update/reset/desactivar/validar | Acciones `clave_operativa.*`; `reason_code` obligatorio en mutaciones; auditoría fail-closed en la misma transacción; validación auditada (`validated`, `validation_failed`, `blocked`) | `ClaveOperativaController`, `ClaveOperativaApiTest`, `AuditActionTest` |
| A2 | A | `CierreService` aceptaba claves legacy de usuarios/ancestros | `validarClaveCierre` exige actor y solo consulta la clave propia de la taquilla; sin fallback legacy | `ClaveCierreTest`, `CierreCajaTest`, `AuditoriaCierreTest`, `DivergenciaRolTest` |
| A3 | A | Cascada B no alcanzaba overrides legacy (columnas de banca/grupo/taquilla) | `aplicarCascada` ajusta también columnas legacy de descendientes; `cascadear()` se invoca desde los controllers legacy | `EntidadConfiguracionApiTest::test_cascada_b_ajusta_override_legacy_de_la_banca` |
| A4 | M | Anular venta no revertía el contador acumulado | `ContadorVentasService::revertir` + `ApuestaService::revertirContadores`, invocado por `TicketAnulacionService` | `ContadorVentasTest` (reversión por servicio y por anulación real) |
| A5 | M | Histórico no encontraba tickets anulados ni taquillas soft-deleted | `TicketController::show` con `withTrashed`; `Ticket::taquilla()` incluye soft-deleted; sin loads duplicados | `TicketHistoricoSoftDeletedTest` |
| A6 | M | Permisos retirados de comisiones no estaban en `RETIRED_PERMISSIONS` | `view_comisiones` y `manage_comisiones` agregados al retiro | `SyncPermissionsCommandTest`, `PermissionCatalogTest` |
| A7 | M | `created_by` concedía/negaba acceso en `UserPolicy` | La autorización sigue el árbol; `created_by` no concede ni niega | `CreatedByTest`, `UserPolicy` |
| A8 | M | `limite_tiempo` sin validar ni cascadear | Validación y cascada en `JuegoLimiteService`; controllers lo envían | `CascadaLimitesTest`, `JuegoLimiteServiceTest` |
| A9 | M | `limites_schema` mandaba solo en el panel; backend aceptaba columnas fijas | `validarClavesEsquema` fail-closed sobre columnas soportadas; el panel filtra con `CAMPOS_SOPORTADOS` | `TipoJuegoEsquemaTest`, `panel/src/utils/limites.ts` |
| A10 | M | Taquilla legacy sin `agencia_id` rompía la cadena de configuración/participación | El padre directo es el grupo; `hijosDe(Grupo)` incluye taquillas sin agencia | `ParticipacionTaquillaSinAgenciaTest` |
| A11 | D | Faltaban tests de clave, cascada, contador, histórico y schema | Tests nuevos y ampliados (ver tabla) | Suite completa |
| A12 | D | Docs de fase desactualizados (estado, conteos 36/34, matriz de auditoría) | `phase-3b.md`, `decisiones-tomadas.md`, `decisiones-pendientes.md`, `incidencias-suite-f3b.md` y este documento | — |
| A13 | D | Docblocks stale; `MaxVentasTotales` sin implementación; VOs del kernel sin uso; operadores runtime | Deuda documentada; no bloquea F3b (ver abajo) | — |

## A13 — deuda aceptada al cierre

- `ParametroConfiguracion::MaxVentasTotales` sigue en el catálogo del kernel,
  pero no se persiste por entidad: el límite efectivo de ventas es
  `juego_limites.limite_maximo` (contador A). Se retira o implementa cuando se
  decida el nivel agencia/taquilla.
- Los VOs de `Lotto\Kernel\Juegos` (`TipoJuego`, `EsquemaLimites`,
  `CampoLimite`) se usan en la validación del schema; no quedan VOs sin uso.
- Docblocks y operadores runtime se revisan en la limpieza de F4.

## Resultado

Los hallazgos A1–A10 quedaron corregidos y cubiertos por tests. A11–A13
quedaron cubiertos o documentados. Suite completa y kernel al cierre: ver
[`incidencias-suite-f3b.md`](incidencias-suite-f3b.md).
