# Matriz de auditoría de invariantes

**Fuente normativa:** [`design.md`](../../openspec/changes/kernel-identidad-jerarquia/design.md) §2.1, §2.3 y §2.4. Los cambios deliberados están en [`proposal.md`](../../openspec/changes/kernel-identidad-jerarquia/proposal.md) §4.
**Estado de implementación:** [`phase-0.md`](phase-0.md) a [`phase-3.md`](phase-3.md).
**Detalle de Fase 3:** [`auditoria-fase-3.md`](auditoria-fase-3.md).

Esta matriz es un índice de trazabilidad para el agente que audita diffs. **No
reemplaza el diseño**: si hay conflicto, manda `design.md`.

## Cómo leerla

| Estado | Significado |
|---|---|
| **Hecho** | Implementado y con evidencia ejecutable |
| **Parcial** | Hay una parte (kernel, DB o legacy), pero falta integración o caso de uso |
| **Pendiente** | No implementado; pertenece a una fase posterior |

La columna **Fase** indica dónde se implementa o se implementó. Un invariante
`Pendiente` no debe exigirse en un diff de una fase anterior.

## Identidad

| ID | Regla | Fase | Implementación | Evidencia | Estado |
|---|---|---|---|---|---|
| I1 | Un rol por usuario | 1/4 | Spatie `assignRole`/`syncRoles` (legacy) | Tests de roles actuales | Parcial |
| I2 | El nivel se deriva del rol | 1/3.3 | `Rol::nivel()`, `ResolverActor` | `RolTest`, `ResolverActorTest` | Hecho |
| I3 | El vínculo es coherente con el rol | 3.3 | `ResolverActor` valida nivel del operador | `ResolverActorTest` (incluye nivel incoherente) | Hecho |
| I4 | Taquilla requiere cadena activa para autenticarse | 4 | `verify.mac`, cadena activa en login y corte operativo por ancestro | `ActivacionEntidadesTest`, `AgenciaScopeTest` | Hecho |
| I5 | Sin rol no hay login (403) | 4 | `AuthController` (sin rol y sin operador activo: sin token) | `AuditoriaAuthTest`, `LoginSinOperadorActivoTest` | Hecho |
| I6 | Un super_master es intocable desde otro árbol | 5c | Alcance por árbol y protecciones HTTP de super_master | `SuperAlcanceTest`, `SuperMasterNoDesactivablePorHttpTest`, `BorradoSuperMasterDenegadoYSinRutasLiteralesDeEscrituraTest` | Hecho |
| I7 | `created_by` es metadata, no capacidad | 1/2 | Modelos y auditoría; todavía autoriza en usuarios | Tests de usuarios/auditoría | Parcial (D-01) |
| I8 | El rol es inmutable | 5a | Edición de usuario con rol inmutable | `UsuarioRolInmutableTest` | Hecho |
| I9 | Un operador activo por entidad, seis niveles | 2/5b | Único activo en DB (índice parcial en PostgreSQL) y rechazo de dominio en el alta | `EntidadesRaizYOperadoresTest`, `OperadorActivoUnicoPorEntidadTest`, `OperadorActivoUnicoCarreraRealTest` | Hecho |
| I10 | Mismo rol idempotente; rol distinto es error | 5a | Asignación de rol en la edición de usuarios | `UsuarioRolInmutableTest` | Hecho |
| I11 | Provisioning de super_master crea entidad + usuario + vínculo | 5d | Comando CLI de provisioning con auditoría exigida | `ProvisionSuperMasterByCliTest` | Hecho |
| I12 | `super_master` no es asignable por HTTP | 5d | Alta de super_master solo por CLI | `ProvisionSuperMasterByCliTest` | Hecho |
| I13 | Un usuario siempre es operador, nunca un nodo | 2/6 | Columnas `users.*_id` retiradas; la API deriva el ámbito del operador activo | Tests de entidades y contratos de usuario | Hecho |
| I14 | `system_admin` fuera del árbol | 5e | Tabla de principales de sistema fuera del árbol y alcance global acotado | `ProvisionSystemAdminByCliTest` | Hecho |
| I15 | `system_admin` solo por CLI | 5e | Alta solo por CLI de provisioning | `ProvisionSystemAdminByCliTest` | Hecho |
| I16 | Toda acción de `system_admin` auditada y append-only | 5e | Acciones auditadas fail-closed y append-only por privilegios de rol | `ProvisionSystemAdminByCliTest` y tests de auditoría | Hecho |
| I17 | `system_admin` no borrable/degradable por negocio | 5e | Protecciones de edición y borrado por HTTP | Tests de usuarios y del principal de sistema | Hecho |

## Jerarquía y alcance

| ID | Regla | Fase | Implementación | Evidencia | Estado |
|---|---|---|---|---|---|
| H1 | Solo el subárbol propio es visible/gestionable/operable | 3.2/3.4–3.6 | `PoliticaAlcance`; usuarios en 3.4; gestión en 3.5; visibilidad/operación de recursos en 3.6; listados legacy | `PoliticaAlcanceTest`, `ResolverNodoTest`, `GestionUsuariosTest`, `AlcanceEntidadesGestionTest`, `AlcanceRecursosContractTest`, `AlcanceUsuariosSinOperadorTest` | Parcial (D-02/D-03/D-06) |
| H2 | Master sin bancas = vacío, nunca global | 3.2/3.3 | `Actor`, `Alcance::para`, `ResolverActor`; el listado de usuarios usa `created_by` | `PoliticaAlcanceTest`, `ResolverActorTest` | Parcial (D-10) |
| H3 | Ver, gestionar y operar son decisiones independientes | 3.2 | `PoliticaAlcance` métodos separados | `PoliticaAlcanceTest` | Hecho (kernel) |
| H4 | Árbol de seis niveles | 3.1a | `NodoJerarquico`, `CadenaJerarquica` | `NodoJerarquicoTest`, `CadenaJerarquicaTest` | Hecho |
| H5 | Las decisiones son puras (sin `abort`, sin queries) | 3.2/3.7 | `PoliticaAlcance`; `ArquitecturaAlcanceTest` | `KernelBoundaryTest`, `ArquitecturaAlcanceTest` | Hecho |
| H6 | `permission:` de ruta es la puerta gruesa; la política es la fina | 3.4–3.6 | Rutas actuales + política | Tests de rutas y alcance | Parcial (CI sin trigger PR; D-08) |
| H7 | Todo nodo excepto super_master tiene padre | 3.1a/2 | `NodoJerarquico`; FKs de DB | `NodoJerarquicoTest` | Hecho (kernel) |
| H8 | Todo master pertenece a exactamente un super_master | 2 | `masters.super_master_id` NOT NULL | `EntidadesRaizYOperadoresTest` | Hecho (DB) |
| H9 | Ningún actor de negocio es global; solo system_admin | 3.2/5e | `Actor`, `Alcance`; system_admin acotado sin árbol propio | `ActorTest`, `AlcanceTest`, `ProvisionSystemAdminByCliTest` | Hecho |
| H10 | Acceso entre árboles prohibido, incluso entre super_masters | 3.2/3.4–3.6 | `PoliticaAlcance`; usuarios en 3.4; gestión en 3.5; visibilidad/operación de recursos en 3.6; listados legacy | `PoliticaAlcanceTest`, `GestionUsuariosTest`, `AlcanceEntidadesGestionTest`, `AlcanceRecursosContractTest` | Parcial (D-02/D-03/D-06) |

> Autogestión: la política pura permite que un nodo se gestione a sí mismo
> (`jerarquía >=`); la fachada legacy todavía niega la banca propia. Se alinea
> en 3.5 con test y anuncio (cambio de comportamiento).

## Perfil de producto

| ID | Regla | Fase | Implementación | Evidencia | Estado |
|---|---|---|---|---|---|
| P1 | La matriz de capacidades es la única fuente del seeder | 1 | `PerfilLoteria` + `RolesAndPermissionsSeeder` | `PerfilLoteriaTest` | Hecho |
| P2 | El bypass de super_master aplica solo a abilities del catálogo | 4 | `PoliticaCapacidades` pendiente | — | Pendiente |
| P3 | El perfil no cambia los identificadores de rol persistidos | 1 | `PerfilLoteria` | `PerfilLoteriaTest` | Hecho/Parcial |

## Cambios de comportamiento deliberados

| ID | Cambio | Fase | Implementación | Evidencia | Estado |
|---|---|---|---|---|---|
| B1 | Inmutabilidad del rol | 5a | Rol inmutable tras la creación | `UsuarioRolInmutableTest` | Hecho |
| B2 | Un operador activo por entidad | 5b | Único activo en DB y rechazo de dominio ante concurrencia | `EntidadesRaizYOperadoresTest`, `OperadorActivoUnicoCarreraRealTest` | Hecho |
| B3 | Aislamiento de super_master | 5c | Intocable desde otro árbol y sin desactivación/borrado por HTTP | `SuperAlcanceTest`, `SuperMasterNoDesactivablePorHttpTest` | Hecho |
| B4 | Provisioning de super_master | 5d | Provisioning por CLI con auditoría exigida | `ProvisionSuperMasterByCliTest` | Hecho |
| B5 | `master_id` es `masters.id` | 2 | `masters.super_master_id` y `bancas.master_id` NOT NULL | `MasterIndexTest`, `BancaMasterIdTest` | Hecho |
| B6 | Todos los niveles son entidades | 2/6 | Proyecciones `users.*_id` retiradas; el árbol es la única fuente | Tests de entidades y contratos | Hecho |
| B7 | `system_admin` global auditado | 5e | Global, auditado y acotado por privilegios de rol | `ProvisionSystemAdminByCliTest` y tests de alcance | Hecho |

## Fases

| Fase | Estado | Documento |
|---|---|---|
| 0 | Cerrada | [`phase-0.md`](phase-0.md) |
| 1 | Cerrada | [`phase-1.md`](phase-1.md) |
| 2 | Cerrada | [`phase-2.md`](phase-2.md) |
| 3 | En curso | [`phase-3.md`](phase-3.md) |
| 4 | Cerrada en la rama acumulada de la factory (adaptadores Laravel) | [`phase-4b.md`](phase-4b.md) |
| 5a–5e | Cerradas en la rama acumulada de la factory | [`phase-5.md`](phase-5.md) |
| 6 | Cerrada en lotto-app (adopción en lotto-sport solo planeada) | [`phase-6.md`](phase-6.md) |

## Cómo auditar un diff

1. Identificar el PR, la fase/slice y el par `base..head`.
2. Leer el `Scope` del PR y la sección correspondiente de `phase-3.md` (o de la fase que aplique).
3. Ejecutar `git diff base..head` y comparar los archivos tocados con la columna **Implementación**.
4. Para cada regla tocada, verificar que exista un test en la columna **Evidencia**.
5. Verificar que `packages/kernel` no importe `Illuminate\`/`App\`, no consulte DB y no use `abort`.
6. Si el diff cambia una regla, verificar que `design.md` y el documento de fase se hayan actualizado.
7. No exigir invariantes `Pendiente` de fases posteriores. El PR solo responde por las reglas que declara en su `Scope`.

## Fuentes y memoria

- La fuente normativa es `openspec/changes/kernel-identidad-jerarquia/design.md`.
- Engram solo guarda decisiones puntuales (#852 múltiples super_masters, #853 proposal, #854 system_admin). **No hay una memoria de `PoliticaAlcance`**: no la uses como fuente de la política.
- Los PRs describen el alcance de cada slice, pero no son normativos.
