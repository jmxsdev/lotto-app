# Decisiones pendientes — Fase 3 / Fase 4

**Actualizado:** 2026-12-07.
**Alcance:** decisiones abiertas del kernel de identidad, jerarquía y alcance.
**Origen:** límites de Fase 2, auditoría de Fase 3 (#119–#124) y cierre de Fase 3.

> Este es el único registro de decisiones pendientes del kernel. `phase-3.md`,
> `auditoria-fase-3.md` y `auditoria-invariantes.md` referencian este archivo;
> no crear listas paralelas.

## Índice

- **A. Decisiones de negocio de la auditoría F3:** D-01 a D-06.
- **B. Decisiones de proceso/operación:** D-07 a D-09.
- **C. Identidad y operadores (arrastradas de Fase 2):** límites y borrado de
  usuarios operadores.

---

## A. Decisiones de negocio de la auditoría F3

### D-01 — `created_by` como capacidad y H2 del listado

**Fusiona:** la antigua D-01 (`created_by` como capacidad) y D-10 (H2 en el
listado de usuarios).

**Contexto:** `UserPolicy::canManageTarget()` y `applyToUsuarios()` autorizan
con `created_by` (el usuario que creó la fila). El diseño INV-I7 dice que
`created_by` es metadata y que el dominio no lo lee para autorizar. La matriz
`auditoria-invariantes.md` lo marca como “Parcial”, pero el código todavía lo
usa como capacidad.

Efectos concretos:

- `UserPolicy` concede `update`/`delete` si `target.created_by === actor.id`.
- `applyToUsuarios()` agrega `orWhere('created_by', $actor->id)` en cada rama.
- Un master sin bancas devuelve los usuarios que creó, no un listado vacío
  (H2: “master sin bancas = vacío, nunca global”).

**Opciones:**

1. **Eliminar el grant por `created_by`** y dejar solo la regla de subárbol.
   Es lo alineado con INV-I7, pero puede quitar acceso a usuarios creados por
   un actor fuera de su subárbol (caso que el legacy permitía).
2. **Mantenerlo como excepción documentada** y bajar INV-I7 a “Parcial” hasta
   F4/F6, cuando se complete el modelo de operadores.

**Recomendación:** opción 1 si el producto confirma que un actor solo debe
gestionar su subárbol; opción 2 si hay flujos reales que dependen de
“creador puede gestionar aunque el usuario esté fuera de su árbol”.

**Afecta:** `UserPolicy`, `AlcanceService::applyToUsuarios`,
`AlcanceService::aplicarUsuariosDeMaster`, tests de usuarios,
`auditoria-invariantes.md` (I7/H2).

**Estado:** en análisis; ver la propuesta detallada en
[`decisiones-tomadas.md`](decisiones-tomadas.md) D-01. No implementar hasta que
pase a “Tomada”.

---

### D-02 — Visibilidad global del `super_master` en listados

**Contexto:** la gestión de entidades ya aplica H10 (un super_master no gestiona
otro árbol), pero la **visibilidad/listado** sigue global:

- `applyToUsuarios()`: raíz `SuperMaster` → `whereRaw('1=1')`.
- `applyToBancas()`: `super_master` → sin filtro.
- `applyToAuditoria()`: `super_master` → histórico global.
- `ticketVisible()`: agencia/super/sin rol → global (contrato TICKETS; ver D-03).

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

**Afecta:** `AlcanceService`, `SuperBancaScopeTest`,
`AlcanceRecursosContractTest`, `auditoria-invariantes.md` (H1/H10),
`phase-3.md`.

**Estado:** no implementado; requiere decisión.

---

### D-03 — Ticket: paridad global de agencia/super/sin rol

**Contexto:** `ticketVisible()` conserva la paridad con `TicketController::show`:
agencia, super_master y usuarios sin rol ven tickets de cualquier árbol. Esto
choca con H10 y, para `sinRol`, con INV-I5 (“sin rol ⇒ no hay login”). Es la
cara específica de tickets de D-02.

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

**Estado:** no implementado; requiere decisión y verificación de middleware.

---

### D-04 — Campos editables de la ficha propia de banca

**Contexto:** `BancaController@update` permite a una banca editar `name`,
`config`, `monedas_permitidas`, `vigencia_premios`, `tiempo_eliminacion` y
contacto. El PR #122 habla de “contacto/configuración”, pero no hay una lista
blanca de producto. Los tests solo cubren contacto. Ver D-05 para la UI.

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

### D-05 — Panel de autogestión de banca

**Contexto:** la feature #122 es API-only. `AdminLayout` solo muestra “Bancas”
a super_master/master y `bancas/detalle` mantiene `canEditBanca` para esos
roles. Una banca no tiene menú ni formulario editable. Ver D-04 para los
campos.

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

### D-06 — Auditoría para banca/grupo/agencia/taquilla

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

## B. Decisiones de proceso/operación

### D-07 — Re-seed de permisos en bases existentes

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

### D-08 — CI con trigger de PR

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

### D-09 — Suite completa y evidencia de cierre

**Contexto:** la auditoría marca “Fase 3 cerrada” con la suite completa de la
app sin correr. El usuario ejecutará Paratest manualmente con la suite completa
incluyendo el kernel.

**Comando acordado:**

```bash
cd /home/gzuz/Documentos/lotto-app-worktrees/kernel-identidad/backend
composer test:parallel && vendor/bin/phpunit --configuration=packages/kernel/phpunit.xml
```

**Estado:** el `GRANT` para `lotto_kernel_test_test\_%` ya se aplicó y una
corrida paralela mínima de 2 procesos pasó (3/3). La última suite completa del
usuario quedó en 1924/1930; los 6 fallos eran fixtures de H10 y ya se
corrigieron (39/39 en los tres archivos afectados). Falta la corrida completa
final del usuario; el resultado se anota en `phase-3.md` cuando esté disponible.

---

## C. Identidad y operadores (arrastradas de Fase 2)

> Estos límites siguen vigentes al cierre de Fase 3; no se resolvieron en F3.

### Límites conocidos de Fase 2

- `bancas.master_id` sigue nullable. El `NOT NULL` del diseño llega con el caso
  de uso de creación de master + operador (Fase 4).
- `POST /users` con `role=master` todavía no crea entidad ni operador; por eso
  "Nuevo Master" está deshabilitado en el panel.
- El flujo "Sin master"/desvincular banca se mantiene hasta que `master_id` sea
  obligatorio (Fase 4).
- La regla de la clave de cierre queda parked hasta que se defina el negocio.

### Borrado de usuarios que son operadores

**Contexto**

En el Modelo B, `users` es identidad y cada entidad de la jerarquía tiene como
máximo un operador activo (`operadores`); exactamente uno es el objetivo del
dominio. Un usuario con rol `master` no es el master: es el operador de una fila
`masters`.

**Comportamiento actual**

- `User` no usa `SoftDeletes`; `DELETE /users/{id}` hace un `DELETE` real.
- `bancas.master_id` es nullable y apunta a `masters.id` con `nullOnDelete`
  (post-switch de Fase 2).
- `operadores.user_id` apunta a `users.id` con `cascadeOnDelete`.
- `POST /users` con `role=master` todavía no crea la entidad `masters` ni el
  operador; la creación llega con el caso de uso de Fase 4.
- `UserPolicy::delete` permite a un super_master borrar a un usuario que no sea
  super_master, incluido un master con bancas.
- `UserController::destroy` no verifica si el usuario es operador de una
  entidad con hijos.

**Supuesto de migración de Fase 2**

La migración `2026_11_28_000001_switch_bancas_master_id_to_masters` es
**fresh-only**: asume que `bancas.master_id` ya apunta a `masters.id` o que la
tabla está vacía. Si detecta valores que no existen en `masters`, aborta con un
mensaje explícito antes de tocar la FK. No hay backfill de ids de `users` a
entidades en esta fase.

Para desarrollo: `php artisan migrate:fresh --seed`. Para una base con datos:
primero hay que backfillear entidades/operadores y remapear `bancas.master_id`;
eso queda para F4 o para un comando dedicado.

**Escenarios**

1. **Borrar un master**
   - `bancas.master_id` sigue apuntando a `masters.id` (la entidad no se borra);
   - `operadores` se borra por cascada;
   - la entidad `masters` queda sin operador.

2. **Borrar un usuario banca/grupo/agencia/taquilla**
   - su fila en `operadores` se borra;
   - la entidad queda sin operador.

3. **Soft-delete de una entidad**
   - la entidad queda con `deleted_at`;
   - su operador sigue `active = 1` apuntando a una entidad invisible.

**Opciones**

| Opción | Qué hace | Ventaja | Coste |
|---|---|---|---|
| A. Bloquear | 422 si el usuario es operador de una entidad con hijos | Simple, no pierde datos | No resuelve la baja del usuario |
| B. Desactivar | `active = false` en user y operador; la entidad se conserva | Coherente con el dominio | Cambia el contrato de `DELETE` |
| C. Reasignar | Transferir el operador a otro usuario | Mantiene la entidad operativa | Flujo de producto y auditoría |
| D. Cascada | Borrar entidad + operador | Consistencia | Pierde histórico y jerarquía |

**Recomendación**

- **Interino:** A (422) para no dejar entidades sin operador.
- **Destino:** B (desactivación) para usuarios que son operadores; el hard
  delete queda para usuarios sin entidades o para un comando administrativo.
- C solo si el producto necesita transferir una entidad entre usuarios.

**Relación con D-01:** la decisión de `created_by` puede afectar quién puede
borrar a un usuario, pero no reemplaza esta decisión de ciclo de vida del
operador.

**Preguntas abiertas**

- ¿`DELETE /users` se mantiene y cambia de semántica, o se agrega
  `PATCH /users/{id}/deactivate`?
- ¿Un master puede quedar sin operador en un estado de mantenimiento?
- ¿Qué pasa con las bancas de un master desactivado? ¿Se desactivan en cascada
  o quedan visibles para el super_master?
- ¿La transferencia de operador es una operación de negocio o solo de soporte?

**Cuándo decidir**

Antes de implementar los casos de uso de identidad de Fase 4. El switch de
`bancas.master_id` ya ocurrió en Fase 2; esta decisión no lo bloquea.
