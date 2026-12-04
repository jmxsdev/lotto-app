# Fase 3 — Alcance puro

**Estado:** en curso. 3.1a, 3.1b, 3.2 y 3.3 cerrados; 3.4+ pendientes.
**Fecha:** 2026-12-03.
**Rama actual:** `feat/phase-3-resolver-actor` (PR #116).
**Auditoría:** [`auditoria-fase-3.md`](auditoria-fase-3.md).

## Objetivo

Mover las reglas de visibilidad, gestión, operación y creación al kernel como
una política pura (`PoliticaAlcance`), dejando `AlcanceService` como fachada.
La fase es behavior-preserving: la app debe responder igual.

## Qué se entregó

### 3.1a — Nodos y cadena (#112)

- `TipoActor` (`Negocio` | `Sistema`).
- `NodoId` (nivel + id).
- `CadenaJerarquica`: camino desde `super_master` hasta el padre, sin
  duplicados y con orden validado.
- `NodoJerarquico`: solo `super_master` es raíz; el padre debe ser del nivel
  inmediato; `nivel()` derivado del id.

### 3.1b — Alcance y actor (#113)

- `Alcance`: `Global`, `Subarbol(raices efectivas)` o `Vacio`.
- `Decision`: `Permitido` o `Denegado(motivo)`.
- `Actor`: sistema sin rol/nivel/raíces; negocio con rol, nivel y raíces
  efectivas.
- `Alcance::para(Actor)`: global para sistema; subárbol de las raíces para
  negocio; vacío sin raíces.

### 3.2 — Política de alcance (#114)

- `Recurso`: nodo sobre el que se evalúa la visibilidad.
- `NodoJerarquico` acepta una `CadenaJerarquica` opcional; si se provee, debe
  terminar en el padre inmediato.
- `PoliticaAlcance` implementa:
  - `visibilidad(Actor, Recurso): Alcance`.
  - `puedeGestionar(Actor, NodoJerarquico): Decision`.
  - `puedeOperar(Actor, NodoJerarquico): Decision`.
  - `puedeCrear(Actor, Rol, NodoJerarquico): Decision`.

### 3.3 — Resolver de actor (#116)

- `ResolverActor` traduce un `User` Eloquent al `Actor` puro del kernel.
- La raíz efectiva es la entidad del operador activo: super_master, master,
  banca, grupo, agencia o taquilla.
- Sin operador o con operador inactivo: `Actor` sin raíces y alcance vacío.
- Un operador de nivel distinto al rol lanza una excepción descriptiva.
- `system_admin` se reconoce como `Actor::sistema`; su tabla y provisioning
  llegan en Fase 5e.
- Tests: 6/6, 47 assertions.

## Decisiones clave

| Tema | Decisión |
|---|---|
| Raíces de `Actor` | Raíces efectivas: el nodo propio del actor, mismo nivel que su rol. Un master usa su entidad master; una banca su banca; un super_master su super_master |
| Alcance | `Global` solo para el actor de sistema; negocio = subárbol de sus raíces; sin raíces = vacío |
| Visibilidad | Un recurso es visible si es una raíz o su cadena contiene una raíz |
| Gestionar/operar | Dentro del alcance y jerarquía del actor >= jerarquía del nodo |
| Crear | Padre en alcance, rol hijo del nivel del padre y jerarquía del actor >= al padre |
| `super_master` | Solo por provisioning; el actor de sistema puede, el HTTP lo rechaza aparte |
| Diferencia gestionar/operar | Comparten la regla de jerarquía por ahora; se separan al integrar cada recurso |

## Archivos

- `backend/packages/kernel/src/Identidad/Domain/TipoActor.php`
- `backend/packages/kernel/src/Jerarquia/Domain/NodoId.php`
- `backend/packages/kernel/src/Jerarquia/Domain/CadenaJerarquica.php`
- `backend/packages/kernel/src/Jerarquia/Domain/NodoJerarquico.php`
- `backend/packages/kernel/src/Jerarquia/Domain/Alcance.php`
- `backend/packages/kernel/src/Jerarquia/Domain/Decision.php`
- `backend/packages/kernel/src/Jerarquia/Domain/Actor.php`
- `backend/packages/kernel/src/Jerarquia/Domain/Recurso.php`
- `backend/packages/kernel/src/Jerarquia/Domain/PoliticaAlcance.php`
- Tests en `backend/packages/kernel/tests/Domain/`.

## Tests

- Kernel suite completa: **73/73, 160 assertions, 17 ms**.
- `PoliticaAlcanceTest`: **8/8, 30 assertions**.
- `ResolverActorTest`: **6/6, 47 assertions**.
- `vendor/bin/pint --test` → passed.
- CI: la suite del kernel corre en `push` a `main`; no hay trigger de PR.

## Pendiente

| Slice | Qué falta |
|---|---|
| 3.4 | `AlcanceService` como fachada para usuarios; `UserPolicy` delega |
| 3.5 | Fachada para bancas, grupos, agencias y taquillas |
| 3.6 | Fachada para apuestas, tickets, cierres, límites, comisiones, reportes y auditoría |
| 3.7 | Limpieza de ramas legacy, contract tests y cierre de la fase |

## Límites conocidos

- No hay integración con la app todavía: `AlcanceService` y `UserPolicy` siguen
  teniendo la lógica. `ResolverActor` es un adaptador de la app; en Fase 4/6 se
  mueve a `kernel-laravel` detrás de puertos.
- `puedeGestionar` y `puedeOperar` comparten regla; la diferencia se aplica al
  integrar cada recurso.
- La regla objetivo permite que un nodo se gestione a sí mismo (`>=`). La regla
  legacy `puedeGestionarBanca` solo permite super_master/master; 3.4 debe
  alinearla con test y anuncio (cambio de comportamiento).
- La suite completa de la app no se corrió para Fase 3.
- La política pura requiere que el resolver provea la cadena de ancestros para
  nodos que no son raíz.

## Siguiente

3.4: usar `ResolverActor` en `AlcanceService` y delegar el primer recurso
(usuarios) en `PoliticaAlcance`, sin cambiar respuestas.
