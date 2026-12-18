# Fase 5 — Invariantes de identidad pendientes (5a–5e)

**Estado:** propuesta/agregado. Fuente de alcance: `docs/kernel/auditoria-invariantes.md`
(filas I8–I17, B1–B4, B7, H9). Cada subfase es una unidad ejecutable con su propia
spec, tests y gates; el orden recomendado es 5a → 5b → 5c → 5d → 5e.

| Subfase | Alcance | Invariantes |
|---|---|---|
| 5a | **Rol inmutable**: asignar el mismo rol es idempotente; cambiarlo es error | I8, I10, B1 |
| 5b | **Un operador activo por entidad** (seis niveles): el chequeo en dominio/repositorio además del único-activo en DB | I9, B2 |
| 5c | **Aislamiento de super_master**: intocable desde otro árbol | I6, B3 |
| 5d | **Provisioning de super_master por CLI** (entidad + usuario + vínculo, auditado); super_master no asignable por HTTP | I11, I12, B4 |
| 5e | **system_admin**: fuera del árbol, solo por CLI (`system-admin:provision`), auditoría append-only de sus acciones, no borrable ni degradable por roles de negocio | I14–I17, B7, H9 |

## Fuera de alcance (Fase 6)

- Retiro de las proyecciones legacy `users.*_id` (I13, B6) cuando el árbol sea la única fuente.
- Roles de BD: `app_rw` (DML sin DDL), `migrations` (DDL solo en despliegues),
  `readonly_analytics` (SELECT), adaptados al motor en uso.
- Verificación residual de I4/I5 (cadena activa para autenticarse; sin rol no hay login)
  tras los adaptadores de auth/dispositivo.

## Gates por subfase

- Tests nuevos que fijen cada invariante + focalizados existentes del módulo verdes.
- Kernel puro verde si se toca (idealmente no en 5a–5e salvo puertos necesarios).
- `migrate:fresh --seed` pasa si hay migración nueva.
- Pint pass. Naming descriptivo: prohibidos códigos de fase en código/comentarios/tests/commits.
- Suite completa de la rama acumulada al cierre de la fase (corrida por el supervisor).
