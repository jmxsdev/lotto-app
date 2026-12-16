# limites Specification

**Estado**: implementado (sincronizado con F3b-05c/05d y la remediación F3b, 2026-12-15)

## Purpose

Límites por juego y moneda (`juego_limites`: `limite_minimo`, `limite_maximo`, `limite_tiempo`) sobre entidad genérica `entidad_tipo`/`entidad_id` para los seis niveles (R4), con compatibilidad de payloads legacy `banca_id`/`grupo_id`/`taquilla_id`. El catálogo `tipos_juego.limites_schema` define las columnas válidas por tipo; `% Participación` (campo con `source: participaciones`) no vive en `juego_limites` sino en el módulo de participaciones. Sin `porcentaje_pago` ni `participacion` legacy.

## Requirements

### Requirement: Campos de límite

La API MUST aceptar y serializar `limite_minimo`, `limite_maximo` y `limite_tiempo`. `fraccion` MUST ignorarse (no se persiste ni se serializa). `porcentaje_pago` y `participacion` MUST NOT aceptarse ni serializarse.

#### Scenario: limite_tiempo se persiste

- GIVEN un PUT/batch con `limite_tiempo`
- WHEN se procesa
- THEN se persiste y se serializa en la respuesta

#### Scenario: fraccion se ignora

- GIVEN un ítem con `fraccion` y un campo de límite vigente
- WHEN se procesa
- THEN `fraccion` no se persiste y la operación responde 200

#### Scenario: Ítem sin campos configurables

- GIVEN un ítem que solo tiene campos ignorados
- WHEN se procesa
- THEN responde 422

### Requirement: Schema del tipo de juego fail-closed

`JuegoLimiteService::validarClavesEsquema` MUST rechazar con 422 toda clave de límite que no esté en el `limites_schema` del tipo del juego (intersección con las columnas soportadas). Si el juego **no tiene tipo con schema**, MUST aceptar solo las columnas básicas (`limite_minimo`, `limite_maximo`, `limite_tiempo`) y rechazar cualquier otra clave con 422 (fail-closed, nunca ignorar en silencio).

#### Scenario: Clave fuera del schema

- GIVEN un juego con tipo cuyo schema no incluye `limite_tiempo`
- WHEN se envía `limite_tiempo`
- THEN responde 422

#### Scenario: Juego sin tipo

- GIVEN un juego sin `tipo_id`/tipo
- WHEN se envía una clave desconocida
- THEN responde 422 y no se persiste nada

#### Scenario: Juego sin tipo con columnas básicas

- GIVEN un juego sin tipo
- WHEN se envía `limite_minimo` y `limite_tiempo`
- THEN se aceptan

### Requirement: Autorización antes que validación

`JuegoController::updateLimites` MUST ejecutar la autorización de alcance (`authorizeEscrituraLimite`) ANTES de validar schema o restrictividad. Un actor fuera de alcance MUST recibir 403, nunca 422 con datos ajenos.

#### Scenario: Fuera de alcance con payload inválido

- GIVEN un actor fuera del alcance de la banca objetivo
- WHEN escribe límites con una clave inventada
- THEN responde 403

### Requirement: Alcance de escritura

La escritura (PUT/DELETE/batch) MUST exigir `manage_limites`. El **super_master** MUST quedar acotado a su árbol en `DELETE /limites/{limite}` (fail-closed sin operador activo). `master` sobre sus bancas; `banca` solo su subárbol; `grupo` su grupo y taquillas; `agencia` su agencia y sus taquillas (R4; `manage_limites` en agencia, no en taquilla); `taquilla` sin gestión. La cadena `grupo_id`/`taquilla_id` del payload MUST pertenecer a la entidad autorizada.

#### Scenario: Super no borra límite ajeno

- GIVEN un límite de una banca fuera del árbol del super
- WHEN el super intenta eliminarlo
- THEN responde 403 y la fila permanece

#### Scenario: Super sin operador

- GIVEN un super_master sin operador activo
- WHEN intenta eliminar un límite
- THEN responde 403

#### Scenario: Banca escribe en subárbol ajeno

- GIVEN una banca A y un `grupo_id` de la banca B
- WHEN escribe límites
- THEN responde 403

### Requirement: Restrictividad y cascada B

El hijo MUST cumplir `limite_maximo ≤ padre`, `limite_minimo ≥ padre` y `limite_tiempo ≤ padre`. Si un padre baja su máximo o sube su mínimo, la cascada B MUST ajustar los overrides de sus descendientes. `null` explícito en un campo de límite MUST borrar la fila (volver a heredar).

#### Scenario: Hijo supera máximo

- GIVEN banca máximo 100 y grupo envía 120
- WHEN se valida
- THEN responde 422

#### Scenario: Null hereda

- GIVEN una fila propia de grupo
- WHEN se envía `limite_maximo: null`
- THEN la fila se elimina y el grupo hereda del padre

### Requirement: Panel de límites data-driven

El panel MUST mostrar las columnas según el `limites_schema` de cada juego (las columnas ajenas al schema del juego no se muestran como input editable) e incluir `% Participación` (fuente `participaciones`) como columna de solo lectura cuando el contexto provee la participación. La pestaña “Límites por juego” de “Mi entidad” MUST reutilizar `crearTablaLimites` en modo entidad (no solo un link a `/limites`).

#### Scenario: Columnas por schema

- GIVEN un juego cuyo schema no define `limite_tiempo`
- WHEN se renderiza la tabla
- THEN no aparece un input de tiempo para ese juego

#### Scenario: % Participación visible

- GIVEN la tabla de límites de entidad con proveedor de participación
- WHEN se renderiza
- THEN la columna `% Participación` muestra el porcentaje asignado en solo lectura
