# Fase 2 — Entidades raíz y `bancas.master_id` como entidad

**Estado:** cerrada.
**Fecha de cierre:** 2026-12-02.
**Rama final:** `feat/panel-masters-entities` (PR #111).
**Commits:** #106 `0eccc8c`, #107 `cc38d8c`, #108 `1586e7b`, #109 `13cf058`, #110 `3bcaf6b`, #111 `348ddc8` + `8388bba`.

## Objetivo

Convertir `super_master` y `master` en entidades con un operador, y cambiar
`bancas.master_id` de `users.id` a `masters.id`. Incluye el panel para que
trabaje con ids de entidad.

## Qué se entregó

### Esquema y dominio

- Tablas `super_masters`, `masters` y `operadores`.
- Modelos `SuperMaster`, `Master`, `Operador`; relaciones `operador` en los seis
  niveles.
- Morph map estable: `super_master`, `master`, `banca`, `grupo`, `agencia`,
  `taquilla`.
- `EntidadesRaizSeeder` y `OperadoresSeeder`; el seed crea raíces y vínculos.
- `Banca::master()` devuelve `Master`; `Master::bancas()` es la relación inversa.
- `User::bancas()` resuelve las bancas del operador master con
  `HasManyThrough`; las relaciones `operador` filtran `active`.
- `User::masterBancaIds()` usa la entidad master, no el id del usuario.

### API y servicios

- `bancas.master_id` apunta a `masters.id`; `BancaController` valida
  `exists:masters,id` y guarda el id de la entidad.
- `GET /masters` lista entidades master con su operador y bancas; paginado,
  con bancas ligeras (`id`, `master_id`, `name`, `code`) y campos
  `user_active`/`entity_active`.
- `CierreService` resuelve el usuario master por
  `banca->master->operador->user_id`.
- `AgenciasBackfill` (retirado luego: la agencia obligatoria lo dejó sin objeto) usaba `master_entity_id`.
- El panel usa `GET /masters` para el select de banca y para la página de
  masters; los contadores del sidebar usan el `total` del paginador.

### Correcciones de la revisión

- La migración de `master_id` es idempotente, valida huérfanos y tiene mensajes
  descriptivos (sin referencias al ciclo de trabajo).
- `GrupoController::destroy` rechaza grupos con agencias, no solo con taquillas.
- `masters.astro` escapa valores; `detalle.astro` construye opciones con
  `textContent`; el XSS sistémico quedó documentado en
  `docs/panel/xss-hardening.md`.

## Decisiones clave

| Tema | Decisión |
|---|---|
| Modelo | `users` es identidad; cada entidad tiene un operador activo como máximo, exactamente uno como objetivo |
| `bancas.master_id` | Apunta a `masters.id`; sigue **nullable** en Fase 2 |
| `NOT NULL` | Llega con el caso de uso de creación de master + operador (Fase 4) |
| `POST /users` master | Solo crea el usuario; no crea `masters` ni `operadores`; el botón “Nuevo Master” queda deshabilitado |
| “Sin master”/desvincular | Se mantiene mientras `master_id` sea nullable; Fase 4 lo elimina |
| Migración | Fresh-only: no hay backfill de ids de usuario a entidades |
| Merge | #110 y #111 son una unidad funcional; no separar el switch del panel |

## Archivos

Los detalles por PR están en #106–#111. Los grupos principales:

- **Kernel/app:** `Banca`, `Master`, `User`, `BancaController`,
  `UserController`, `CierreService`.
- **Esquema:** migraciones `super_masters`, `masters`, `operadores` y
  `switch_bancas_master_id_to_masters`.
- **Seeders/factories:** `UsersSeeder`, `EntidadesRaizSeeder`, `OperadoresSeeder`,
  `SuperMasterFactory`, `MasterFactory`, `BancaFactory`.
- **Panel:** `bancas/detalle.astro`, `masters.astro`, `AdminLayout.astro`,
  `utils/html.ts`.
- **Tests:** `MasterIndexTest`, `MastersPanelTest`, `BancaMasterIdTest`,
  `EntidadesRaizYOperadoresTest` y los tests de alcance/entidades actualizados.

## Tests

- Suite completa final: **1.880 tests, 1.880 passed, 0 skips, 11.954 assertions,
  2.036 s (33m56s)**.
- La variante con un guard de “super_master con entidad” para `POST /users`
  produjo 7 fallos en tests legacy de rol; el guard se revirtió y la suite final
  pasó.
- `php artisan migrate:fresh --seed` y `vendor/bin/pint --test` verificados.

## Límites conocidos

- `bancas.master_id` sigue nullable.
- `POST /users` con `role=master` no crea entidad ni operador.
- El flujo “Sin master”/desvincular banca se mantiene.
- La migración asume `migrate:fresh` en desarrollo.
- La suite completa necesitó `log_bin_trust_function_creators=1` en MySQL.

## Siguiente

Fase 3: política de alcance pura y `AlcanceService` como fachada.
