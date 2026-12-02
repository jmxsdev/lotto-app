# Decisiones pendientes antes de Fase 4

## Límites conocidos de Fase 2

- `bancas.master_id` sigue nullable. El `NOT NULL` del diseño llega con el caso
  de uso de creación de master + operador (Fase 4).
- `POST /users` con `role=master` todavía no crea entidad ni operador; por eso
  "Nuevo Master" está deshabilitado en el panel.
- El flujo "Sin master"/desvincular banca se mantiene hasta que `master_id` sea
  obligatorio (Fase 4).
- La regla de la clave de cierre queda parked hasta que se defina el negocio.

## Borrado de usuarios que son operadores

### Contexto

En el Modelo B, `users` es identidad y cada entidad de la jerarquía tiene como
máximo un operador activo (`operadores`); exactamente uno es el objetivo del
dominio. Un usuario con rol `master` no es el master: es el operador de una fila
`masters`.

### Comportamiento actual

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

### Supuesto de migración de Fase 2

La migración `2026_11_28_000001_switch_bancas_master_id_to_masters` es
**fresh-only**: asume que `bancas.master_id` ya apunta a `masters.id` o que la
tabla está vacía. Si detecta valores que no existen en `masters`, aborta con un
mensaje explícito antes de tocar la FK. No hay backfill de ids de `users` a
entidades en esta fase.

Para desarrollo: `php artisan migrate:fresh --seed`. Para una base con datos:
primero hay que backfillear entidades/operadores y remapear `bancas.master_id`;
eso queda para F4 o para un comando dedicado.

### Escenarios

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

### Opciones

| Opción | Qué hace | Ventaja | Coste |
|---|---|---|---|
| A. Bloquear | 422 si el usuario es operador de una entidad con hijos | Simple, no pierde datos | No resuelve la baja del usuario |
| B. Desactivar | `active = false` en user y operador; la entidad se conserva | Coherente con el dominio | Cambia el contrato de `DELETE` |
| C. Reasignar | Transferir el operador a otro usuario | Mantiene la entidad operativa | Flujo de producto y auditoría |
| D. Cascada | Borrar entidad + operador | Consistencia | Pierde histórico y jerarquía |

### Recomendación

- **Interino:** A (422) para no dejar entidades sin operador.
- **Destino:** B (desactivación) para usuarios que son operadores; el hard
  delete queda para usuarios sin entidades o para un comando administrativo.
- C solo si el producto necesita transferir una entidad entre usuarios.

### Preguntas abiertas

- ¿`DELETE /users` se mantiene y cambia de semántica, o se agrega
  `PATCH /users/{id}/deactivate`?
- ¿Un master puede quedar sin operador en un estado de mantenimiento?
- ¿Qué pasa con las bancas de un master desactivado? ¿Se desactivan en cascada
  o quedan visibles para el super_master?
- ¿La transferencia de operador es una operación de negocio o solo de soporte?

### Cuándo decidir

Antes de implementar los casos de uso de identidad de Fase 4. El switch de
`bancas.master_id` ya ocurrió en Fase 2; esta decisión no lo bloquea.
