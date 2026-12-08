# Auditoría de Fase 3 — Alcance puro

**Fuente normativa:** [`design.md`](../../openspec/changes/kernel-identidad-jerarquia/design.md) §2.1, §2.3 y §2.4.
**Estado de la fase:** [`phase-3.md`](phase-3.md).
**Matriz general:** [`auditoria-invariantes.md`](auditoria-invariantes.md).

Fase 3 mueve las reglas de alcance al kernel sin cambiar el comportamiento de
la app. La auditoría debe comprobar que cada diff implementa **solo** la regla
que declara y que tiene evidencia ejecutable.

## Slices

| Slice | PR | Archivos principales | Tests | Estado |
|---|---|---|---|---|
| 3.1a — Nodos y cadena | #112 (`1850482` + `ac37fd5`) | `TipoActor`, `NodoId`, `CadenaJerarquica`, `NodoJerarquico` | `NodoIdTest`, `CadenaJerarquicaTest`, `NodoJerarquicoTest` | Cerrado |
| 3.1b — Alcance y actor | #113 (`0f30066` + `272adf6` + `a0280d4`) | `Alcance`, `Decision`, `Actor` | `AlcanceTest`, `DecisionTest`, `ActorTest` | Cerrado |
| 3.2 — Política de alcance | #114 (`d0256f0`) | `Recurso`, `PoliticaAlcance`, `NodoJerarquico` con cadena; ajustes de raíces | `PoliticaAlcanceTest` + tests de nodos | Cerrado |
| 3.3 — Resolver de actor | #116 (`dd97e46` + `4ff6f30`) | `ResolverActor` | `ResolverActorTest` | Cerrado |
| 3.4a — Decisión de usuarios | #119 | `ResolverNodo`, `AlcanceService::usuarioEnSubarbol`, `UserPolicy` | `ResolverNodoTest`, tests de usuarios | Cerrado (single-target) |
| 3.4b — Listado/creación de usuarios | #120 | `applyToUsuarios`, `ResolverNodo::padreParaRol`, `canCreate`/`canAssign` | `GestionUsuariosTest`, `AlcanceServiceScopeTest`, `UsuarioRolApiTest` | Cerrado |
| 3.5a — Gestión de entidades | #121 | `AlcanceService::puedeGestionar`, `applyToBancas` | `AlcanceEntidadesGestionTest`, `AlcanceServiceScopeTest` | Cerrado (banca/grupo/agencia; taquilla legacy) |
| 3.5b — Autogestión de banca | #122 | `BancaController`, `PerfilLoteria` | `BancaSelfUpdateTest`, `PermissionCatalogTest` | Cerrado |
| 3.6 — Operación de recursos | #123 | `ResolverNodo::paraRecurso`, `AlcanceService::visibilidadDeRecurso`, `puedeOperarTaquilla`, `bancasParaComisiones`, `applyToAuditoria` | `AlcanceRecursosContractTest`, `AlcanceEntidadesTest`, `ComisionesApiTest`, `AuditoriaLecturaTest` | Cerrado (listados legacy) |
| 3.7 — Cierre | #124 | `AlcanceService::puedeCrearPara`, `UserPolicy`, `ArquitecturaAlcanceTest`, contrato de recursos | `ArquitecturaAlcanceTest`, `AlcanceRecursosContractTest`, suite ampliada | Cerrado (limpieza legacy en F4/6) |
| Post-cierre — Auditoría | `feat/phase-3-auditoria-fixes` | fallback sin operador, banca self, H10, cadenas, service locator | `AlcanceUsuariosSinOperadorTest`, `ResolverNodoTest`, `ResolverActorTest`, `AlcanceEntidadesGestionTest`, `BancaSelfUpdateTest` | Verificado: 1930/12182 + kernel 76/76; pendiente merge |

## Matriz por regla

| Regla | Fuente | Implementación | Evidencia | Estado |
|---|---|---|---|---|
| Raíces efectivas: nodo propio del actor, mismo nivel que su rol | design §2.3 | `Actor`, `Alcance::para`, `ResolverActor` | `ActorTest`, `AlcanceTest`, `ResolverActorTest` | Hecho |
| `system_admin` es el único alcance global | design §2.3/§2.4 | `Actor::sistema`, `Alcance::para` | `ActorTest`, `AlcanceTest` | Hecho (kernel) |
| Actor de negocio sin raíces → alcance vacío | design §2.4 (H2) | `Actor`, `Alcance::para`, `ResolverActor` | `AlcanceTest`, `ResolverActorTest` | Hecho |
| Cadena completa desde `super_master`, orden y sin duplicados | design §2.1/§2.4 (H4/H7) | `CadenaJerarquica` | `CadenaJerarquicaTest` | Hecho |
| Solo `super_master` es raíz; padre del nivel inmediato | design §2.4 (H7) | `NodoJerarquico` | `NodoJerarquicoTest` | Hecho |
| Cadena opcional del nodo debe terminar en el padre | design §2.3 | `NodoJerarquico` | `NodoJerarquicoTest` | Hecho |
| Visibilidad = raíz o cadena que contiene una raíz | design §2.3 | `PoliticaAlcance::visibilidad` | `PoliticaAlcanceTest` | Hecho (kernel) |
| Gestionar = en alcance + jerarquía >= nodo | design §2.3 | `PoliticaAlcance::puedeGestionar` | `PoliticaAlcanceTest` | Hecho (kernel) |
| Operar = en alcance + jerarquía >= nodo | design §2.3 | `PoliticaAlcance::puedeOperar` | `PoliticaAlcanceTest` | Hecho (kernel); misma regla que gestionar por ahora |
| Crear = padre en alcance + rol hijo del padre + jerarquía suficiente | design §2.3 | `PoliticaAlcance::puedeCrear` | `PoliticaAlcanceTest` | Hecho (kernel) |
| `super_master` solo por provisioning | design B4 | `PoliticaAlcance::puedeCrear` deniega a negocio | `PoliticaAlcanceTest` | Hecho (política); CLI en F5d |
| Decisiones puras, sin DB, sin `abort`, sin Laravel | design §2.4 (H5) | `PoliticaAlcance` | `KernelBoundaryTest` + tests | Hecho |
| `User` → `Actor` desde operador activo | design §2.3/§5.4 | `ResolverActor` | `ResolverActorTest` | Hecho (app) |
| Sin operador o inactivo → sin raíces | design §2.4 (H2) | `ResolverActor` | `ResolverActorTest` | Hecho (app) |
| `User`/entidad → `NodoJerarquico` con cadena | design §2.1/§2.3 | `ResolverNodo` | `ResolverNodoTest` | Hecho (app) |
| `UserPolicy` delega la decisión single-target | design §2.3/§2.4 (H1) | `AlcanceService::usuarioEnSubarbol`, `UserPolicy::canManageTarget` | `ResolverNodoTest`, tests de usuarios | Hecho (usuarios); entidades/operación pendientes |
| `applyToUsuarios` usa raíces efectivas con fallback legacy | design §2.4 (H1) | `AlcanceService::applyToUsuarios` | `GestionUsuariosTest`, `AlcanceServiceScopeTest` | Hecho (app) |
| `canCreate`/`canAssign` delegan en `PoliticaAlcance::puedeCrear` | design §2.3 | `ResolverNodo::padreParaRol`, `AlcanceService::puedeCrear`, `UserPolicy` | `UsuarioRolApiTest`, `AgenciaScopeTest` | Hecho (app); fallback sin operador y master/super_master legacy |
| `puedeGestionar` de banca/grupo/agencia usa la política pura | design §2.3 (H1) | `AlcanceService::puedeGestionar` | `AlcanceEntidadesGestionTest`, `AlcancePoliciesTest` | Hecho (banca/grupo/agencia); taquilla/límites legacy |
| Banca lista solo su propia banca | design §2.3 | `AlcanceService::applyToBancas` | `AlcanceServiceScopeTest`, `SuperBancaScopeTest` | Hecho (app) |
| Autogestión de banca limitada a ficha | design §2.3 | `BancaController`, `PerfilLoteria` | `BancaSelfUpdateTest`, `PermissionCatalogTest` | Hecho (app); sin crear/alternar/eliminar |
| Recurso → nodo de su taquilla (apuesta/ticket/cierre) | design §2.3 | `ResolverNodo::paraRecurso`, `AlcanceService::visibilidadDeRecurso` | `AlcanceRecursosContractTest` | Hecho (app) |
| Operar taquilla según política pura | design §2.3 | `AlcanceService::puedeOperarTaquilla` | `AlcanceRecursosContractTest`, `AlcanceEntidadesTest` | Hecho (app); agencia→grupo legacy |
| Comisiones y auditoría por raíz | design §2.3/§2.4 (H1) | `bancasParaComisiones`, `applyToAuditoria` | `AlcanceRecursosContractTest`, `ComisionesApiTest`, `AuditoriaLecturaTest` | Hecho (app); super sin filtro/global |
| Límites por nivel más específico | design §2.3 | `ResolverNodo::paraLimite`, `limiteVisible` | `AlcanceRecursosContractTest`, `LimitesScopedApiTest` | Parcial (agencia/grupo herencia legacy) |
| La política pura y los resolvers solo viven en la fachada | design §2.4 (H5) | `AlcanceService::puedeCrearPara`, `ArquitecturaAlcanceTest` | `ArquitecturaAlcanceTest` | Hecho |
| `usuarioEnSubarbol` sin operador → null y fallback legacy | design §2.3/§2.4 (H1) | `AlcanceService::usuarioEnSubarbol` | `AlcanceUsuariosSinOperadorTest` | Hecho |
| Banca sin operador se gestiona a sí misma | design §2.3 | `puedeGestionarBanca` legacy por `banca_id` | `BancaSelfUpdateTest`, `AlcanceEntidadesGestionTest` | Hecho |
| Super_master no gestiona entidades de otro árbol (H10) | design §2.4 (H10) | `puedeGestionarEntidadPura` | `AlcanceEntidadesGestionTest` | Hecho (test negativo) |
| Cadenas incompletas y límite con taquilla sin cadena | design §2.1/§2.3 | `ResolverNodo` | `ResolverNodoTest` | Hecho |
| `ResolverActor` rechaza nivel incoherente | design §2.3 (I3) | `ResolverActor` | `ResolverActorTest` | Hecho (test) |

## Cobertura por diff

| Diff | Qué debe contener | Qué NO debe contener |
|---|---|---|
| 3.1a | Objetos de nodo/cadena + tests + validaciones | `PoliticaAlcance`, integración con app |
| 3.1b | `Alcance`, `Decision`, `Actor` + tests | Resolver Eloquent, fachada |
| 3.2 | `Recurso`, `PoliticaAlcance`, cadena de `NodoJerarquico`, tests, design/phase actualizados | Cambios en `AlcanceService`, controllers o DB |
| 3.3 | `ResolverActor` + tests | Cambios de comportamiento en `AlcanceService` |
| 3.4a | `ResolverNodo`, `AlcanceService::usuarioEnSubarbol`, `UserPolicy` + tests | Listado/create legacy, entidades, controllers |
| 3.4b | `applyToUsuarios`, `padreParaRol`, `canCreate`/`canAssign` + tests | Entidades u operación |
| 3.5a | `puedeGestionar` de banca/grupo/agencia, `applyToBancas` + tests | Taquilla/límites/operación, permisos o guardas de banca |
| 3.5b | `BancaController`, `PerfilLoteria`, permisos y guardas de banca + tests | Taquilla/límites/operación o cambios de UI |
| 3.6 | Decisiones de recursos (visibilidad, operación, comisiones, auditoría) + tests | Listados legacy, herencia de límites o cambios de UI |
| 3.7 | `puedeCrearPara`, centralización de resolvers, contract tests y cierre de contrato/arquitectura | Limpieza legacy (F4/6) o cambios de comportamiento no anunciados |

## Checklist para auditar un diff de Fase 3

1. **Scope:** ¿el diff toca solo los archivos que declara el PR?
2. **Regla:** ¿cada regla nueva o modificada está en la matriz y tiene test?
3. **Diseño:** si cambió una regla (por ejemplo, raíces efectivas), ¿se actualizaron `design.md` y `phase-3.md`?
4. **Pureza:** `packages/kernel` no importa `Illuminate\`/`App\`, no consulta DB y no usa `abort`.
5. **Comportamiento:** ¿el diff es behavior-preserving? En 3.1–3.3 no debe tocar `AlcanceService` ni respuestas HTTP.
6. **Pendientes:** ¿el PR intenta cubrir un invariante de una fase posterior sin declararlo? Eso es un flag.
7. **Evidencia:** tests verdes y Pint; el kernel corre sin DB.
8. **Fachada:** `PoliticaAlcance` solo se usa en `AlcanceService`; `ResolverActor`/`ResolverNodo` no salen de la capa de alcance.

## Límites conocidos

- La gestión de banca/grupo/agencia y las decisiones de recursos delegan en la política pura; los listados siguen legacy para Fase 4/6.
- Deuda declarada en `decisiones-pendientes.md`: created_by/H2 (D-01, fusión de la antigua D-10), visibilidad global de super (D-02), ticket (D-03), campos de banca (D-04), panel (D-05), auditoría por rol (D-06), permisos (D-07), CI (D-08) y suite completa (D-09).
- El fallback sin operador se retira cuando Fase 4 complete el vínculo operador→entidad.
- Ticket conserva la paridad global de agencia y super_master; auditoría conserva el histórico global de super_master; los límites conservan la herencia legacy de agencia y grupo.
- La autogestión de banca queda limitada a su ficha (contacto/configuración): no crea, alterna ni elimina su banca.
- `ResolverActor` y `ResolverNodo` son adaptadores de app; en Fase 4/6 se mueven a `kernel-laravel`.
- `canCreate`/`canAssign` delegan para banca/grupo/agencia/taquilla con fallback legacy si el actor no tiene operador activo; master y super_master siguen legacy.
- `puedeGestionar` y `puedeOperar` comparten la regla de jerarquía; 3.6 integró operación y visibilidad de recursos.
- H10: la política pura niega entidades de otro árbol, incluso entre super_masters; los tests de entidades usan árboles dentro del actor.
- `system_admin` se reconoce en `ResolverActor`, pero su tabla, provisioning y auditoría son Fase 5e.
- `bancas.master_id` sigue nullable; una banca sin master no se puede representar como `NodoJerarquico` válido.
- La suite completa de la app no se corrió para Fase 3.
