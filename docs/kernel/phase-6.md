# Fase 6 — Cierre técnico: legacy fuera, cierre compartido y PostgreSQL

**Estado:** propuesta/agregado. Fuente: `docs/kernel/auditoria-invariantes.md` (I13, B6),
`docs/kernel/decisiones-pendientes.md` (deudas técnicas) y decisiones del dueño registradas
el 2026-12-18. Todo lo de esta fase se construye **una sola vez en el kernel** para que lo
reutilicen tanto **lotto-app** como **lotto-sport**.

## Unidades

| Unidad | Alcance |
|---|---|
| 6a | **Retiro de proyecciones legacy de usuarios**: eliminar las columnas `users.*_id`; la fuente de verdad es el árbol de entidades + operadores activos |
| 6b | **Residuales de autenticación**: verificar I4 (cadena activa para autenticarse) e I5 (sin rol no hay login) contra los adaptadores de auth/dispositivo ya construidos |
| 6c | **Roles de base de datos**: `app_rw` (DML sin DDL), `migrations` (DDL solo en despliegues), `readonly_analytics` (SELECT), adaptados al motor en uso |
| 6d | **Extracción del cierre de caja al kernel (compartido)**: dominio puro nuevo de cierre (validación de clave, arqueo/saldos, permisos) + adaptador de persistencia en `kernel-laravel`; lotto-app y lotto-sport delegan en él en lugar de mantener `CierreService` propios. Sin cambio de comportamiento observable |
| 6e | **Migración de lotto-app a PostgreSQL (compartido)**: un solo motor para ambos sistemas. ENUMs→`varchar`+CHECK, triggers de auditoría→`RAISE EXCEPTION`/revocación de privilegios, único-activo→índice único parcial, unsigned→bigint, JSON→jsonb, collation explícita, revalidación de probes de concurrencia (Read Committed), CI/tests con servicio PostgreSQL (matriz MySQL+PostgreSQL para adaptadores) |

## Orden y rationale

Primero la extracción del cierre (6d) sobre el motor actual y después la migración
(6e) mueve kernel, adaptadores y cierre juntos una sola vez — así no se paga la
migración del módulo de cierre dos veces. lotto-sport ya corre PostgreSQL 16, así
que la migración deja un único motor, backups y operación compartidos.

## Gates de cierre

- Suite completa verde sobre la rama acumulada; kernel puro verde; panel compila.
- `migrate:fresh --seed` pasa en el motor destino; probes de concurrencia revalidados.
- Matriz de invariantes actualizada (I13/B6 cerrados; filas de roles de BD según aplique).
- Naming descriptivo: sin códigos de fase en código/comentarios/tests/commits.
- Sin push/PR/merge sin evidencia y aprobación del dueño sobre la mesa.
