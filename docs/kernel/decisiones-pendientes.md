# Decisiones pendientes antes de Fase 4

## Borrado de usuarios que son operadores

### Contexto

En el Modelo B, `users` es identidad y cada entidad de la jerarquía tiene
exactamente un operador activo (`operadores`). Un usuario con rol `master` no es
el master: es el operador de una fila `masters`.

### Comportamiento actual

- `User` no usa `SoftDeletes`; `DELETE /users/{id}` hace un `DELETE` real.
- `bancas.master_id` es nullable y apunta a `users.id` con `nullOnDelete`.
- `operadores.user_id` apunta a `users.id` con `cascadeOnDelete`.
- `UserPolicy::delete` permite a un super_master borrar a un usuario que no sea
  super_master, incluido un master con bancas.
- `UserController::destroy` no verifica si el usuario es operador de una
  entidad con hijos.

### Escenarios

1. **Borrar un master hoy**
   - `bancas.master_id` queda `NULL`;
   - `operadores` se borra por cascada;
   - la entidad `masters` queda sin operador.

2. **Borrar un master después del switch de Fase 2**
   - la banca sigue apuntando a `masters.id`;
   - `operadores` se borra por cascada;
   - la entidad `masters` queda sin operador.

3. **Borrar un usuario banca/grupo/agencia/taquilla**
   - su fila en `operadores` se borra;
   - la entidad queda sin operador.

4. **Soft-delete de una entidad**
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

Antes de implementar los casos de uso de identidad de Fase 4. No bloquea el
switch de `bancas.master_id` de Fase 2.
