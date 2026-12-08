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

## Orden recomendado

1. **Ajustes de alcance:** F3b-01, F3b-02, F3b-03.
2. **Fundaciones:** F3b-04 (ficha), F3b-05 (configuración), F3b-06 (contador).
3. **Permisos:** F3b-07.
4. **Panel base:** F3b-08 (ficha + configuración).
5. **Clave y participación:** F3b-09, F3b-10.
6. **Panel participación:** F3b-11.

D-05 puede empezar por la ficha y la configuración; la pestaña de participación
espera a F3b-10.

## Cierre de F3b

- Suite completa (Paratest + kernel) verde.
- Documentación de fase actualizada.
- D-08: el gate sigue siendo local; el trigger de CI por PR queda diferido.
- D-09: la suite final se corre antes de cerrar F3b.

## Fuera de F3b

- **F4:** F2-01 (`master_id` NOT NULL), F2-a (borrado/desactivación de
  operadores), F2-b (`POST /users role=master`).
- **Proceso:** D-08 (CI PR) y D-09 (suite) se ejecutan en el cierre de F3b.
