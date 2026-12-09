# Fase 3b — Módulos y ajustes de alcance

**Estado:** abierta (planificación).
**Base:** #124 (F3 cerrada en la cadena; #125 mergeado).
**Objetivo:** implementar las decisiones D-02 a D-13 en slices revisables, sin
mezclar módulos nuevos con el cierre de F3.
**Decisiones:** [`decisiones-tomadas.md`](decisiones-tomadas.md) y
[`decisiones-pendientes.md`](decisiones-pendientes.md).

## Principios

- F3 se cierra antes de abrir F3b (hecho: #125 → #124).
- Un slice por PR, con tests y docs; presupuesto objetivo ~400 líneas.
- Cada slice se prueba localmente; la suite completa se corre al cierre de F3b.
- No se reintroduce `parent_id` de configuración: se resuelve por la cadena
  actual.
- D-01 sigue vigente: la autorización sigue el árbol actual.

## Slices

| Slice | Decisión | Alcance | Depende de | Tests clave | PR estimado |
|---|---|---|---|---|---|
| **F3b-01** | D-02 | Super_master acotado a su árbol; quitar bypass de `UserPolicy` y listados globales | F3 | `SuperBancaScopeTest`, `AlcancePoliciesTest`, contrato H10 | ~150 |
| **F3b-02** | D-03 | Tickets acotados al árbol; `sinRol` denegado; adaptar `TicketController::show` | F3 | `TicketMasterScopeTest`, `TicketsAuthorizationTest`, contrato | ~180 |
| **F3b-03** | D-06 | Auditoría por nivel: filtros banca/grupo/agencia/taquilla | F3 | `AuditoriaLecturaTest`, contrato de recursos | ~150 |
| **F3b-04** | D-11 | Módulo kernel de ficha contacto/fiscal: value objects, validador, tests | F3 | tests puros del kernel; adaptador después | ~250 |
| **F3b-05** | D-04a | Configuración heredada: catálogo, tabla, resolver, límites, cascada B, sin `parent_id` | F3 | tests puros + app | ~300 |
| **F3b-06** | D-04b | Contador A: entidad + juego + moneda; módulo `Lotto\Kernel\Limites`; adaptador atómico | F3b-05 | tests de contador y concurrencia | ~250 |
| **F3b-07** | D-07 | Seeder como fuente de verdad + comando `permissions:sync` idempotente | F3 | `PermissionCatalogTest`, comando | ~120 |
| **F3b-08** | D-05a | Panel “Mi entidad”: ficha (D-11) + configuración (D-04); identidad read-only | F3b-04, F3b-05, F3b-07 | API + panel | ~300 |
| **F3b-09** | D-12 | Clave operativa heredada: kernel, hash, intentos/lockout, reset auditado | F3b-04 | tests puros + API | ~250 |
| **F3b-10** | D-13 | Participación de ganancias: árbol suma cero, distribución, redondeo | F3b-04 | tests puros + contrato | ~300 |
| **F3b-11** | D-05b | Panel “Participación”: asignar porcentajes a hijos directos, disponible/retenido | F3b-08, F3b-10 | API + panel | ~150 |

Los tamaños son estimaciones; se ajustan al implementar. Si un slice supera el
presupuesto, se corta por recurso, no se mezcla con otro módulo.

## Estado de diseño

| Slice | Diseño | Qué falta |
|---|---|---|
| **F3b-04** | **Completo** | Solo implementar el módulo kernel de ficha y sus tests |
| **F3b-05** | **Completo** | Modelo, matriz, cascada y `sin parent_id` definidos; detalles de migración/caché se resuelven en el slice |
| **F3b-06** | **Completo** | Opción A elegida; falta el diseño atómico de concurrencia |
| **F3b-07** | **Completo** | Seeder + comando; implementación directa |
| **F3b-01** | **Completo** | [Mini-diseño](diseno-alcance-3b.md): bypasses, listados, visibilidad y fixtures de dos árboles |
| **F3b-02** | **Completo** | [Mini-diseño](diseno-alcance-3b.md): ramas agencia/super, `sinRol` y gates de lectura |
| **F3b-03** | **Completo** | [Mini-diseño](diseno-alcance-3b.md): filtros por nivel, permisos e índices |
| **F3b-09** | **Propuesta completa** | [Diseño](diseno-clave-operativa.md): alcance, herencia, intentos/lockout, reset, migración y API. Pendiente de aprobación |
| **F3b-10** | **Propuesta completa** | [Diseño](diseno-participaciones.md): historial, desactivación, movimiento, redondeo y API. Pendiente de aprobación |
| **F3b-08** | **Propuesta completa** | [Diseño](diseno-panel-mi-entidad.md): ficha, config de entidad, reutilización del panel de límites por juego, tipos de juego data-driven, fail-closed y cascada B. Pendiente de aprobación |
| **F3b-11** | **Propuesta completa** | [Diseño](diseno-panel-participacion.md): UI, validaciones y fases. Pendiente de aprobación |

**Resumen:** los 11 slices tienen diseño. F3b-01/02/03/04/05/06/07 están
implementados o en PR; F3b-08/09/10/11 tienen propuesta completa. F3b-09 y
F3b-10 se implementan dentro de F3b (aprobado 2026-12-09).

## Slices adicionales detectados (2026-12-09)

| Slice | Contenido | Depende de |
|---|---|---|
| **F3b-05c** | Catálogo `tipos_juego` data-driven (`limites_schema`, columnas dinámicas, `% Participación` con `source: participaciones`); retira el hardcode de animalitos/tripletas | F3b-05b |
| **F3b-05d** | Alinea entidad vs juego y retira el modelo de tasas/comisiones: quita `max_ventas_totales`, `porcentaje_pago` y `participacion` legacy; `JuegoLimite` queda para mín/máx/tiempo; `% Participación` pasa al módulo de participaciones | F3b-05c |
| **F3b-06c** | Integra el contador de ventas con el flujo de venta, usando `JuegoLimite.limite_maximo` por juego/moneda | F3b-06b |
| **F3b-01b** | Implementa D-01: quita los grants de `created_by` en `UserPolicy` y `AlcanceService` | F3b-01 |
| **F3b-08c** | Página “Mi entidad” en la app taquilla | **Opcional/diferida**; taquilla se gestiona desde el panel por su padre |
| **F3b-10a** | Kernel de participación global + por juego (sin comisiones) | F3b-04/05 |
| **F3b-10b** | Consulta de ganancia (ventas − premios pagados) por juego/total + distribución; sin persistir asientos | F3b-10a |
| **F3b-10c** | Retira `ComisionService`/`ComisionDefault`/`/comisiones` y los reemplaza por participación | F3b-10b |

## Estado de implementación

## Implementación 2026-12-09 (rama `feat/f3b-remaining`)

| Slice | Estado | Pendiente |
|---|---|---|
| **F3b-05c** | Catálogo `tipos_juego` + `limites_schema` + seeder/API | Panel dinámico |
| **F3b-05d** | Config de entidad limitada a monedas/vigencia/tiempo | Retirar `ComisionService`/`% Pago` del panel y API (F3b-10c) |
| **F3b-10a** | Kernel de participación global/por juego | — |
| **F3b-10b** | Consulta ventas − premios pagados + distribución + asignación de porcentajes por API | Panel de participación y escritura desde UI |
| **F3b-08a/b** | — | Auditoría fail-closed, cascada B y panel “Mi entidad” |
| **F3b-09** | — | Clave operativa (diseño propuesto) |
| **F3b-11** | — | Panel de participación |
| **F3b-01b / F3b-06c** | — | D-01 y contador en ventas |

> Los tests nuevos no se ejecutaron en esta sesión (instrucción del usuario).
> El retiro del modelo de tasas/comisiones todavía no se aplicó; la nueva
> participación y el catálogo de tipos ya están en el código.


| Slice | Implementado | PR | Pendiente |
|---|---|---|---|
| F3b-01 | Super_master acotado a su árbol + controladores | #132 | — |
| F3b-02 | Tickets por árbol + gates de lectura | #133 | — |
| F3b-03 | Auditoría por nivel + permisos + índices | #134 | — |
| F3b-04 | Kernel de ficha (value objects + validador) | #127 | — |
| F3b-04b | Tabla `perfiles_entidad` + adaptador + API de perfil | #131 | Panel F3b-08 |
| F3b-05 | Kernel de configuración heredada | #129 | — |
| F3b-05b | Tabla `configuraciones_entidad` + adaptador + API | #129 | Panel F3b-08 |
| F3b-06 | Kernel de contador A | #130 | — |
| F3b-06b | Tabla `contadores_ventas` + adaptador atómico | #130 | Integración con ventas |
| F3b-07 | Comando `permissions:sync` | #128 | — |

- Kernel: **104/104, 242 assertions**.
- APIs/adaptadores: **14/14** (perfil 5, configuración 5, contador 4).
- Permisos: **2/2**.
- Alcance: F3b-01/02/03 con tests puntuales verdes (super, tickets y auditoría por nivel).
- Ajustes de diseño registrados: super sin operador fail-closed; historial con taquillas soft-deleted; `POST /users role=master` 403 hasta F4; auditoría por nivel con permisos en la matriz.
- No se encontraron bloqueos de decisión de negocio.
- La suite completa se corre al cierre de F3b.

## Orden recomendado

1. **Ajustes de alcance:** F3b-01, F3b-02, F3b-03.
2. **Fundaciones:** F3b-04 (ficha), F3b-05 (configuración), F3b-06 (contador).
3. **Permisos:** F3b-07.
4. **Correcciones de configuración:** F3b-05c (tipos de juego) y F3b-05d (entidad vs juego).
5. **Panel base:** F3b-08a (auditoría + cascada B) y F3b-08b (panel).
6. **Clave y participación:** F3b-09 y F3b-10a/10b/10c dentro de F3b.
7. **Panel participación:** F3b-11.
8. **Cierre:** F3b-01b/F3b-06c si se incluyen + suite completa.

D-05 puede empezar por la ficha y la configuración; la pestaña de participación
espera a F3b-10b. El modelo de tasas/comisiones se retira en F3b-05d/F3b-10c.

## Cierre de F3b

- Suite completa (Paratest + kernel) verde.
- Documentación de fase actualizada.
- D-08: el gate sigue siendo local; el trigger de CI por PR queda diferido.
- D-09: la suite final se corre antes de cerrar F3b.

## Fuera de F3b

- **F4:** F2-01 (`master_id` NOT NULL), F2-a (borrado/desactivación de
  operadores), F2-b (`POST /users role=master`).
- **Proceso:** D-08 (CI PR) y D-09 (suite) se ejecutan en el cierre de F3b.
