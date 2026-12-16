# Incidencias de suite — cierre F3b (2026-12-09)

Contexto: `composer test:parallel` sobre `feat/f3b-remaining` reportó
`1889 tests`, `9 errors` y `65 failures`. El kernel quedó verde
(`113/113`). Este documento registra las causas y las correcciones.

## 1. D-01: fixtures fuera del árbol del super

**Síntoma:** respuestas `403` en tests donde un `super_master` pagaba,
anulaba o consultaba entidades creadas con factories o con `Banca::create`
sin `master_id`.

**Causa:** D-01 limita la autorización al subárbol actual. Muchas fixtures
legacy creaban bancas huérfanas o usaban `MasterFactory` con un super
aleatorio; el super sembrado no podía verlas.

**Fix:**
- `superEntityFor(...)` en los `setUp` de los tests afectados para que las
  factories cuelguen del super sembrado.
- `Tests\TestCase` enlaza las bancas creadas sin `master_id` al primer master
  del super sembrado.
- Fixtures de pagos, tickets, agencias y terminología alineadas.

## 2. `limite_tiempo` dejó de ser un campo dormido

**Síntoma:** tests esperaban que `limite_tiempo` no se persistiera ni se
expusiera.

**Causa:** F3b-05c lo activó como columna real del schema de límites.

**Fix:** `JuegoLimiteServiceTest`, `LimitesApiTest` y `LimitesScopedApiTest`
ahora validan persistencia/exposición de `limite_tiempo`; `fraccion` sigue
dormido.

## 3. Permisos de comisiones retirados

**Síntoma:** conteos y listas de permisos esperaban 36 entradas.

**Causa:** F3b-10c retiró `view_comisiones` y `manage_comisiones`.

**Fix:** catálogo y matriz actualizados a 34 permisos
(`PermissionCatalogTest`, `PerfilLoteriaTest`).

## 4. Retiro del modelo de comisiones

**Síntoma:** tests de `ComisionService`, `ComisionDefault` y `/comisiones`
quedaron obsoletos.

**Fix:** tests eliminados o reemplazados por participación; reportes y cierre
sin cálculo de comisión (`comision_bs_equivalent` histórica en 0).

## 5. Contador transaccional en ventas

**Síntoma:** las instanciaciones directas de `ApuestaService` no inyectaban
el contador.

**Fix:** `ContadorVentasService` es obligatorio; los tests usan
`app(ApuestaService::class)`. La venta y el acumulado comparten transacción.

## 6. Premios vencidos en participación

**Regla:** la ganancia usa premios devengados al marcar ganador, aunque el
ticket venza o no se cobre. Lo visible es solo lo pagado. El monto vencido se
audita en `ticket.expired`.

**Estado:** cubierto por `ParticipacionConsultaApiTest` y
`ExpireUnclaimedPrizesJobTest`.

## Fallos concretos del primer run

- **403 por D-01 en fixtures:** `PagoDevolucionAnulacionTest`,
  `PagoDevolucionRechazosTest`, `PagoEgresoUnicoMutanteTest`, `PagoTipoTest`,
  `PagoIngresoRechazadoTest`, `TicketAnulacionRegresionTest`,
  `TerminologiaTest`, `InformacionFiscalTest`, `AgenciaApiTest`,
  `AgenciaDestroyCascadaTest`, `UsuarioRolApiTest`, `CreatedByTest`,
  `ReporteTest`, `CuadreCajaReportTest`, `EstadisticaTest`.
- **Rutas sin `permission:`:** 13 rutas nuevas de perfil, configuración,
  participación y clave operativa (`RoutePermissionCoverageTest`).
- **Conteo de auditoría:** `AuditAction` pasó de 67 a 71 acciones.
- **Sync de permisos:** la matriz de banca tiene 28 permisos, no 26.
- **Alcance:** tests esperaban super global sin operador, ticket para
  `sin_rol`, ticket global para agencia y grants por `created_by`; se
  alinearon con D-01/D-02/D-03.
- **`limite_tiempo`:** `JuegoLimiteServiceTest` esperaba que siguiera dormido.
- **Comisiones/permisos:** catálogo 36 → 34; tests de comisiones retirados.

## 7. Auditoría de cierre F3b (2026-12-10)

La auditoría del diff completo detectó brechas que se corrigieron en la misma
rama:

- **A1:** clave operativa con motivo obligatorio y auditoría fail-closed
  (`clave_operativa.updated/reset/deactivated/validated/validation_failed/blocked`).
- **A2:** `CierreService` dejó de usar claves legacy de usuarios (superado por R7: clave del ancestro); los tests
  de cierre se migraron a `configurarClaveTaquilla()` y ya no usan
  `users.clave_cierre`.
- **A3:** la cascada B ajusta también los overrides legacy de banca/grupo/taquilla.
- **A4:** anular una venta revierte el contador (`ContadorVentasService::revertir`).
- **A5:** `TicketController::show` usa `withTrashed` y `Ticket::taquilla()`
  incluye taquillas soft-deleted.
- **A8/A9:** `limite_tiempo` y `limites_schema` se validan/cascada en backend.
- **A10:** taquilla sin `agencia_id` hereda del grupo en configuración y
  participación.
- **A11:** tests nuevos `ClaveOperativaApiTest` (auditoría), `ContadorVentasTest`
  (reversión), `TicketHistoricoSoftDeletedTest`, `TipoJuegoEsquemaTest`,
  `ParticipacionTaquillaSinAgenciaTest`, cascada legacy y cascada de tiempo.

Matriz completa: [`auditoria-fase-3b.md`](auditoria-fase-3b.md).

## 8. Segunda pasada de auditoría (2026-12-10)

La verificación independiente del commit `bb29608` detectó brechas residuales
que se corrigieron en el mismo lote:

- **R1 fachada de clave:** `/usuarios/clave-cierre` ya no escribe
  `users.clave_cierre`; opera sobre la clave de la entidad del operador
  (con migración para claves legacy de master/banca/grupo/agencia). La
  taquilla no tiene clave propia ni la configura: el re-cierre usa la clave
  del ancestro más cercano (reajuste R7, §9).
- **R2 bypass de límites:** `PUT /limites/{juego}` rechaza un `juego_id`
  distinto en el cuerpo; schema y restrictividad usan el juego de la ruta.
- **R3 configuración legacy:** `guardarLegacy()` valida contra el padre
  efectivo, sincroniza `configuraciones_entidad` y aplica cascada B tanto en
  altas como en ediciones; los stores dejaron de validar contra columnas
  legacy. Una escritura legacy ya no es una segunda fuente de verdad.
- **R4 contador simétrico:** la reversión solo resta cuando el límite tenía
  `limite_maximo`, igual que la venta.
- **R5 permisos:** `manage_clave_cierre` es el gate de las mutaciones de clave
  y la matriz se extendió a grupo, agencia y taquilla.
- **R6 cobertura:** tests de reset/rollback, lockout, dominio puro de clave,
  sync desde una BD con permisos viejos y target movido de subárbol.

## 9. Tercera pasada — clave de cierre por ancestro (2026-12-12)

La regla de R1/R5 era la opuesta a la de negocio: la taquilla no debe tener
clave propia. Se reajustó:

- la taquilla no configura, resetea ni desactiva claves;
- el cierre resuelve la clave del ancestro más cercano
  (agencia → grupo → banca → master → super_master);
- el lockout se cuenta por actor + taquilla + tipo, aunque la clave sea de la
  banca;
- `cierre.reclosed` y los eventos de validación registran `taquilla_id` y
  `clave_entidad_tipo/id`;
- `manage_clave_cierre` se retira de taquilla (matriz 14);
- migración transaccional de claves de taquilla a ancestros; si el destino tiene una fila inactiva, se reactiva y actualiza el hash (no-op en BD nueva).

Tests nuevos/actualizados: `ResolutorClaveEfectivaTest`, `ClaveCierreTest`,
`ClaveOperativaApiTest`, `CierreCajaTest`, `AuditoriaCierreTest`,
`MigrateTaquillaClavesTest`.

Ajustes de la revisión posterior:

- La validación de clave del cierre corre **antes** de la transacción para que
  los intentos/lockout no se reviertan con el rollback del cierre; hay test
  HTTP del 423.
- La migración es transaccional y reactiva/actualiza una fila inactiva del
  destino en lugar de insertar (evita el choque con el unique).
- El fallo de clave se audita fail-closed en su propia transacción.

## Estado final

- Primer run: `1889 tests`, `9 errors`, `65 failures`.
- Segundo run: `16 failures` (todas por el auto-link global de bancas
  huérfanas; se retiró y se usó `master_id` explícito solo en las fixtures
  que operan como super).
- Run final previo a la auditoría: **`1889/1889 tests`, `12,153 assertions`, 0 fallos**.
- Kernel: **`113/113`**.
- Run final con los fixes de auditoría: **`1898/1898 tests`, `12,216 assertions`,
  0 fallos**; kernel **`113/113`**; panel build verde (28 páginas).
- Run final con la segunda pasada de auditoría: **`1912/1912 tests`,
  `12,287 assertions`, 0 fallos**; kernel **`118/118`**; panel build verde.
- Run final con R3 en altas: **`1916/1916 tests`, `12,310 assertions`, 0 fallos**;
  kernel **`118/118`**; panel build verde.
- Run final con R7 (clave por ancestro): **`1921/1921 tests`,
  `12,333 assertions`, 0 fallos**; kernel **`121/121`**; panel build verde.
- Run final con los ajustes de revisión (upsert de migración, 423 HTTP y
  auditoría fail-closed): **`1924/1924 tests`, `12,356 assertions`, 0 fallos**;
  kernel **`121/121`**; panel build verde.
- Run final con la remediación de auditoría (2026-12-15):
  **`1983/1983 tests`, `12,588 assertions`, 0 fallos**; kernel
  **`133/133`** (`306` assertions); panel build verde (28 páginas); pint limpio.
- Run final con R4 integrada (2026-12-15, merge de `feat/r4-contadores-limites`):
  **`2034/2034 tests`, `12,968 assertions`, 0 fallos**; kernel **`133/133`**;
  panel build verde (28 páginas); `migrate:fresh --seed` OK. Matriz de permisos:
  agencia 21 (`manage_limites` por R4), resto igual (master 34, banca 28, grupo 24,
  taquilla 14).

## 10. Remediación de auditoría (2026-12-15, `feat/f3b-fixes-auditoria`)

La auditoría independiente de `feat/f3b-remaining` @ `b031c72` encontró
bloqueantes y hallazgos que la suite no cubría. Se corrigieron en esta rama:

- **Alcance (S1):** `destroyLimite` acotado al árbol del super; `BancaController` store/update validan `master_id`; `POST /users role=master` 403; `updateLimites` autoriza antes de validar schema.
- **Configuración (S2/S3):** runtime sobre la cadena completa; `null` borra el override; `DELETE /entidades/{tipo}/{id}/configuracion/{clave}`; restricción por nivel; validación de enteros y monedas.
- **Límites y contador (S4/S9):** `limites_schema` fail-closed sin tipo; creación del contador sin carrera (`INSERT ... ON DUPLICATE KEY UPDATE` + `lockForUpdate`); venta always-register y reversión independiente del límite con piso 0.
- **Ficha y clave (S5/S6):** 422 en input anidado; auditoría solo de campos cambiados con email/teléfono/RIF redactados; `ValidadorFicha` con longitudes, caracteres de control y requeridos por tipo; validación de clave fail-closed; `E2eSeeder` siembra `claves_operativas` de la banca (R7).
- **Participación y panel (S7/S8):** consulta de raíz no-super escalada por `asignado/10000`; hijo inactivo 422; `maximo_permitido_bps`/`hijos_afectados`; historial con actor/motivo; movimiento de entidad revalida y re-parenta con auditoría; panel con límites embebidos, `% Participación` por schema, historial, inactivo, solo lectura, `?tab=` y detalle de 422.
- **Docs y OpenSpec (S10/S11):** A13 (`max_ventas_totales` retirado del catálogo kernel); specs sincronizados (`clave-cierre`, `limites`, `catalogo-permisos`, `alcance-super-banca`, `alcance-jerarquico`, `auditoria-lectura`, `comisiones`, `cierre-caja`, `panel-jerarquia`) y docs de fase corregidos.

Tests de regresión nuevos: `SuperAlcanceEscrituraTest`, `MovimientoParticipacionTest`,
`ConfiguracionHerenciaRuntimeTest`, `LimitesSchemaContadorTest`,
`EntidadPerfilAuditoriaTest`, `ClaveOperativaAuditoriaTest`,
`ParticipacionReglasTest`, `OverrideRestriccionesTest` (kernel); integración R4:
`ContadoresSeisNivelesTest`, `LimitesRestrictividadCadenaTest`,
`LimitesSeisNivelesTest`, `MovimientosEntidadTest`, `MovimientosAuditoriaTest`,
`MovimientosConcurrenciaTest`, `MovimientosLockOrderTest`,
`PermisosLimitesPorRolTest`, `RecontarContadoresTest`.

## Lección de fixture

No conviene enlazar globalmente toda banca sin `master_id` al super: rompe
los tests de aislamiento de master. La corrección correcta es declarar el
`master_id` explícito en las fixtures que necesitan que el super vea la
entidad, y dejar las bancas ajenas sin master cuando el test verifica
aislamiento.
