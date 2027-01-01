# alcance-super-banca Specification

**Estado**: implementado (sincronizado con D-02/F3b-01 y la remediación F3b, 2026-12-15)

## Purpose

Alcance jerárquico por árbol para todos los roles, incluido `super_master` (D-02): cada actor ve y gestiona solo su subárbol; sin operador activo el alcance es vacío (fail-closed). `master` queda acotado a sus bancas y descendientes; `agencia` se incorpora al panel (`X-Panel`).

## Requirements

### Requirement: Alcance del super_master

`super_master` MUST quedar acotado a su árbol en visibilidad y gestión (D-02). Sin operador activo (`super_master` sin entidad/operador) MUST recibir resultado vacío/403 (fail-closed). Las mutaciones de límites y bancas MUST respetar ese alcance:
- `DELETE /api/v1/limites/{limite}`: solo límites de bancas de su árbol.
- `POST /bancas` y `PUT /bancas/{id}`: `master_id` solo masters de su árbol.
- `POST /users` con `role=master`: 403 siempre hasta F4 (Ajuste 6).

#### Scenario: Super ve solo su árbol

- GIVEN un super_master con dos árboles de masters
- WHEN lista entidades o tickets
- THEN solo ve los de su árbol

#### Scenario: Super sin operador

- GIVEN un super_master sin operador activo
- WHEN lista o intenta mutar una entidad
- THEN recibe vacío o 403

#### Scenario: Super no borra límite ajeno

- GIVEN un límite de una banca de otro árbol
- WHEN el super intenta eliminarlo
- THEN 403 y la fila permanece

#### Scenario: Super no crea/mueve banca fuera de su árbol

- GIVEN un super_master y un `master_id` de otro árbol
- WHEN crea o reasigna una banca
- THEN 403

#### Scenario: Alta de master bloqueada

- GIVEN un super_master y un `banca_id` de su árbol
- WHEN hace `POST /users` con `role=master`
- THEN 403 y no se crea el usuario

### Requirement: Asociación master↔banca

El sistema MUST persistir `bancas.master_id` (FK a `masters`). Un master sin bancas asignadas MUST NOT ver entidades ajenas (resultado vacío, nunca global).

#### Scenario: Master sin bancas

- GIVEN un master sin bancas asignadas
- WHEN consulta entidades
- THEN obtiene resultado vacío

### Requirement: Alcance en entidades, apuestas, cierres y límites

Todos los roles MUST quedar acotados por `AlcanceService` en listados y decisiones sobre modelos:
- entidades, usuarios, límites y cierres: contexto `ENTIDADES`/`LIMITES`;
- apuestas: `APUESTAS` y `ApuestaPolicy` (super_master y master incluidos en su árbol);
- tickets: `TICKETS` con los seis roles filtrados por árbol (D-03/F3b-02);
- auditoría: `applyToAuditoria` por nivel (D-06), globales solo para super_master.

#### Scenario: Master acotado

- GIVEN un master con bancas propias
- WHEN lista bancas/grupos/taquillas/tickets
- THEN solo ve su subárbol

#### Scenario: Sin vínculo

- GIVEN un usuario sin la cadena de vínculos requerida
- WHEN consulta un listado o un modelo
- THEN falla cerrado (vacío o 403)

### Requirement: Login X-Panel admite rol agencia

El login con `X-Panel` MUST admitir el rol `agencia` y aplicar el mensaje de cadena inactiva; la taquilla MUST usar la app de escritorio.

#### Scenario: Agencia admitida

- GIVEN un usuario agencia activo
- WHEN inicia sesión con `X-Panel`
- THEN accede al panel

#### Scenario: Taquilla rechazada

- GIVEN un usuario taquilla
- WHEN inicia sesión con `X-Panel`
- THEN se rechaza
