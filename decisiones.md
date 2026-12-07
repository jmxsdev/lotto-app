# Decisiones pendientes — Auditoría Fase 3 (#119–#124)

Este archivo lista los hallazgos de la auditoría que **no se implementaron**
porque dependen de una decisión de negocio, producto o diseño aún no
establecida. El resto de correcciones sí quedó implementado en la rama
`feat/phase-3-auditoria-fixes`.

Para cada punto: contexto, opciones, recomendación técnica y archivos
afectados. Al final, la decisión se registra aquí y se implementa en un slice
posterior.

---

## D-01 — `created_by` como capacidad vs metadata (INV-I7)

**Contexto:** `UserPolicy::canManageTarget()` y `applyToUsuarios()` autorizan
con `created_by` (el usuario que creó la fila). El diseño INV-I7 dice que
`created_by` es metadata y que el dominio no lo lee para autorizar. La matriz
`auditoria-invariantes.md` lo marca como “Hecho (legacy)”, lo cual es
contradictorio.

**Opciones:**

1. **Eliminar el grant por `created_by`** y dejar solo la regla de subárbol.
   Es lo alineado con INV-I7, pero puede quitar acceso a usuarios creados por
   un actor fuera de su subárbol (caso que el legacy permitía).
2. **Mantenerlo como excepción documentada** y bajar INV-I7 a “Parcial” hasta
   F4/F6, cuando se complete el modelo de operadores.

**Recomendación:** opción 1 si el producto confirma que un actor solo debe
gestionar su subárbol; opción 2 si hay flujos reales que dependen de
“creador puede gestionar aunque el usuario esté fuera de su árbol”.

**Afecta:** `UserPolicy`, `AlcanceService::applyToUsuarios`, tests de usuarios,
`docs/kernel/auditoria-invariantes.md` (I7). También H2: un master sin bancas
hoy ve los usuarios que creó (`where created_by`), no un listado vacío.

**Estado:** no implementado; requiere decisión.

---

## D-02 — Visibilidad global del `super_master` en listados

**Contexto:** la gestión de entidades ya aplica H10 (un super_master no gestiona
otro árbol), pero la **visibilidad/listado** sigue global:

- `applyToUsuarios()`: raíz `SuperMaster` → `whereRaw('1=1')`.
- `applyToBancas()`: `super_master` → sin filtro.
- `applyToAuditoria()`: `super_master` → histórico global.
- `ticketVisible()`: agencia/super/sin rol → global (contrato TICKETS).

H10 dice “acceso entre árboles prohibido, incluso entre super_masters”. El
diseño de F5c habla del aislamiento de super_master, así que puede ser deuda
consciente.

**Opciones:**

1. **Mantener global hasta F5c** y declararlo explícitamente en la matriz y en
   `phase-3.md` (H1/H10 “Parcial por visibilidad de super_master”).
2. **Acotar ya** los listados al árbol del super_master y agregar tests
   negativos de dos árboles.

**Recomendación:** opción 1 si F5c es el slice de aislamiento; opción 2 si el
producto considera H10 vigente desde Fase 3.

**Afecta:** `AlcanceService`, `SuperBancaScopeTest`, `AlcanceRecursosContractTest`,
`auditoria-invariantes.md` (H1/H10), `phase-3.md`.

**Estado:** no implementado; requiere decisión.

---

## D-03 — Ticket: paridad global de agencia/super/sin rol

**Contexto:** `ticketVisible()` conserva la paridad con `TicketController::show`:
agencia, super_master y usuarios sin rol ven tickets de cualquier árbol. Esto
choca con H10 y, para `sinRol`, con INV-I5 (“sin rol ⇒ no hay login”).

**Opciones:**

1. **Mantener la paridad** como contrato legacy documentado y verificar que la
   ruta tenga `permission:view_tickets` (si el middleware ya bloquea `sinRol`,
   el servicio no es la única defensa).
2. **Acotar agencia/super** al subárbol y **negar `sinRol`** en el servicio.

**Recomendación:** mantener agencia/super si el contrato de tickets lo exige;
negar `sinRol` es una corrección de seguridad que no debería esperar, salvo que
el endpoint ya esté protegido por permiso.

**Afecta:** `AlcanceService::ticketVisible`, `AlcanceRecursosContractTest`,
`TicketController`, rutas.

**Estado:** no implementado; requiere decisión (y verificación de middleware).

---

## D-04 — Campos editables de la ficha propia de banca

**Contexto:** `BancaController@update` permite a una banca editar `name`,
`config`, `monedas_permitidas`, `vigencia_premios`, `tiempo_eliminacion` y
contacto. El PR #122 habla de “contacto/configuración”, pero no hay una lista
blanca de producto. Los tests solo cubren contacto.

**Opciones:**

1. **Solo contacto/ficha**: `name` (¿o inmutable?), rif, email, teléfono,
   dirección, estado, municipio.
2. **Contacto + configuración operativa**: agregar `config`,
   `monedas_permitidas`, `vigencia_premios`, `tiempo_eliminacion`, con tests
   por campo.
3. **Incluir límites** (`limites`) en la autogestión; hoy solo se manejan en
   `store`, no en `update`.

**Recomendación:** definir la lista exacta antes de ampliar; si `name` es
identidad, tratarlo como `code` (inmutable). La configuración operativa
(monedas/vigencias) debería tener una decisión explícita por su impacto.

**Afecta:** `BancaController@update`, `BancaSelfUpdateTest`, `PerfilLoteria`,
panel.

**Estado:** no implementado; requiere decisión.

---

## D-05 — Panel de autogestión de banca

**Contexto:** la feature #122 es API-only. `AdminLayout` solo muestra “Bancas”
a super_master/master y `bancas/detalle` mantiene `canEditBanca` para esos
roles. Una banca no tiene menú ni formulario editable.

**Opciones:**

1. **API-only por ahora**, documentado como límite.
2. **Agregar UI**: menú “Mi banca”, formulario de ficha propia y guards de
   campos inmutables.

**Recomendación:** opción 2 si el objetivo de producto es que la banca edite su
ficha desde el panel; opción 1 si la API es para integraciones.

**Afecta:** `panel/src/layouts/AdminLayout.astro`,
`panel/src/pages/bancas/detalle.astro`, docs de panel.

**Estado:** no implementado; requiere decisión.

---

## D-06 — Auditoría para banca/grupo/agencia/taquilla

**Contexto:** `applyToAuditoria()` solo recolecta raíces `Nivel::Master`. Un
actor banca/grupo/agencia/taquilla con operador termina con `1=0`: no ve
eventos de auditoría. Es el comportamiento legacy (solo super/master), pero H1
habla del subárbol propio.

**Opciones:**

1. **Mantener solo super/master** y declararlo en `phase-3.md` y en
   `AuditoriaLecturaTest`.
2. **Permitir que cada nivel vea los eventos de su subárbol**, filtrando por
   `banca_id`/`grupo_id`/`agencia_id`/`taquilla_id` según corresponda.

**Recomendación:** opción 2 si auditoría es una capacidad operativa de cada
nivel; opción 1 si el histórico es solo para super/master por diseño.

**Afecta:** `AlcanceService::applyToAuditoria`, `AuditoriaLecturaTest`,
`auditoria-fase-3.md`.

**Estado:** no implementado; requiere decisión.

---

## D-07 — Re-seed de permisos en bases existentes

**Contexto:** `PerfilLoteria` pasó a 26 permisos para banca (`view_bancas`,
`manage_bancas`). Los tests usan `DatabaseSeeder` fresco, pero una base
dev/prod existente conserva la matriz vieja hasta correr
`RolesAndPermissionsSeeder`.

**Opciones:**

1. **Documentar** el comando:
   `php artisan db:seed --class=RolesAndPermissionsSeeder --force`.
2. **Automatizar** con un comando idempotente `permissions:sync` o una
   migración de datos.

**Recomendación:** opción 2 para despliegues repetibles; opción 1 como mínimo
antes de habilitar la feature.

**Afecta:** `database/seeders/RolesAndPermissionsSeeder.php`,
`app/Console/Commands`, docs de despliegue.

**Estado:** documentado como pendiente; no se agregó comando.

---

## D-08 — CI con trigger de PR

**Contexto:** `.github/workflows/ci-cd.yml` corre en `push` a `main` y manual
dispatch; no hay trigger de PR. La suite del kernel y la app no bloquean PRs.

**Opciones:**

1. **Agregar `pull_request`** al workflow con la suite de app + kernel.
2. **Mantener push a main** y usar el Paratest manual como gate de revisión.

**Recomendación:** opción 1 si el costo de CI es aceptable; es la única forma
de que H6/contratos se validen antes de merge.

**Afecta:** `.github/workflows/ci-cd.yml`, docs de CI.

**Estado:** no implementado; requiere decisión de proceso/costo.

---

## D-09 — Suite completa y evidencia de cierre

**Contexto:** la auditoría marca “Fase 3 cerrada” con la suite completa de la
app sin correr. El usuario ejecutará Paratest manualmente con la suite completa
incluyendo el kernel.

**Comando acordado:**

```bash
cd /home/gzuz/Documentos/lotto-app-worktrees/kernel-identidad/backend
composer test:parallel && vendor/bin/phpunit --configuration=packages/kernel/phpunit.xml
```

**Estado:** el `GRANT` para `lotto_kernel_test_test\_%` ya se aplicó y una
corrida paralela mínima de 2 procesos pasó (3/3). Falta la corrida completa del
usuario; el resultado se anota en `phase-3.md` cuando esté disponible.

---

## D-10 — `created_by` y H2 en el listado de usuarios

**Contexto:** un master sin bancas devuelve los usuarios que creó
(`where created_by`), no un listado vacío. H2 dice “master sin bancas = vacío,
nunca global”. Es la otra cara de D-01.

**Opciones:**

1. **Eliminar el `created_by`** del listado y devolver vacío.
2. **Mantenerlo** como excepción documentada y bajar H2 a “Parcial”.

**Recomendación:** va unido a D-01; no separar la decisión.

**Afecta:** `AlcanceService::aplicarUsuariosDeMaster`, `GestionUsuariosTest`,
`auditoria-invariantes.md` (H2).

**Estado:** no implementado; requiere decisión.
