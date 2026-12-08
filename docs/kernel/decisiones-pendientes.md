# Decisiones pendientes — Fase 3 / Fase 4

**Actualizado:** 2026-12-07.
**Alcance:** decisiones abiertas del kernel de identidad, jerarquía y alcance.
**Origen:** límites de Fase 2, auditoría de Fase 3 (#119–#124) y cierre de Fase 3.

> D-01, D-02, D-03, D-06 y F2-01 (`master_id` NOT NULL) ya están tomadas; ver
> `decisiones-tomadas.md`. Quedan D-05, D-07, D-08, D-11 (ficha de entidad),
> el borrado de operadores y la clave de cierre.
>
> Este es el único registro de decisiones pendientes del kernel. `phase-3.md`,
> `auditoria-fase-3.md` y `auditoria-invariantes.md` referencian este archivo;
> no crear listas paralelas.

## Índice

- **A. Decisiones de negocio:** D-05 y D-11 pendientes; D-01/D-02/D-03/D-04/D-06 tomadas.
- **B. Decisiones de proceso/operación:** D-07 a D-09.
- **C. Identidad y operadores (arrastradas de Fase 2):** borrado de usuarios
  operadores y pendientes de F2.

---

## A. Decisiones de negocio de la auditoría F3

### D-01 — Tomada: autorización por árbol actual

**Estado:** tomada el 2026-12-07. `created_by` queda como metadata/auditoría;
la autorización de usuarios se decide por el subárbol actual. Un master sin
bancas ve un listado vacío (H2).

El detalle, el ejemplo de movimiento de árbol, las consecuencias y el plan de
implementación están en [`decisiones-tomadas.md`](decisiones-tomadas.md) D-01.

**Implementación:** pendiente; no se tocó código en la decisión.

---

### D-02 — Tomada: super_master limitado a su árbol

**Estado:** tomada el 2026-12-07. El super_master ya no tiene bypass global;
gestión y visibilidad se limitan a su árbol. Ver `decisiones-tomadas.md` D-02.

---

### D-03 — Tomada: tickets siguen el árbol actual

**Estado:** tomada el 2026-12-07. Agencia y super_master se acotan a su árbol;
`sinRol` se deniega. Ver `decisiones-tomadas.md` D-03.

---

### D-04 — Tomada: configuración heredada por árbol

**Estado:** tomada el 2026-12-07. Cada entidad gestiona su configuración dentro
de los parámetros del padre; `max_ventas_totales_bs` es acumulado y se define
por juego con un global de entidad que actúa como default. Ver
`decisiones-tomadas.md` D-04.

**Implementación:** pendiente.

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

### D-11 — En diseño: ficha de contacto y fiscal en el kernel

**Estado:** en diseño (no tomada).
**Contexto:** banca, grupo, taquilla y agencia tienen `rif`, email, teléfono,
dirección, estado y municipio; master y super_master no tienen esos campos. La
validación está duplicada en controllers y no hay un módulo reutilizable para
el otro sistema.

**Propuesta:** módulo puro `Lotto\Kernel\Entidades` con `FichaContacto`,
`FichaFiscal`, `PerfilEntidad` y `ValidadorFicha`; el adaptador Eloquent queda
en la app/`kernel-laravel`. La ficha no se hereda: cada entidad tiene la suya.

**Diseño detallado:** [`diseno-ficha-entidad.md`](diseno-ficha-entidad.md).

**Preguntas abiertas:** qué campos fiscales necesita el otro sistema (RIF,
razón social, dirección fiscal, régimen, retenciones, país); qué entidades
llevan ficha fiscal; tabla genérica vs columnas; reglas de validación por país.

**Implementación:** pendiente.

---

### D-06 — Tomada: auditoría por nivel

**Estado:** tomada el 2026-12-07. Cada nivel ve los eventos de su subárbol;
super_master queda acotado por D-02. Ver `decisiones-tomadas.md` D-06.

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

- **Tomada (F2-01):** `bancas.master_id` será NOT NULL; el alta exige master y
  el flujo "sin master" desaparece. Implementación en F4. Ver
  `decisiones-tomadas.md` F2-01.
- `POST /users` con `role=master` todavía no crea entidad ni operador; por eso
  "Nuevo Master" está deshabilitado en el panel.
- **Consecuencia de F2-01:** el flujo "Sin master"/desvincular banca desaparece;
  implementación en F4.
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
