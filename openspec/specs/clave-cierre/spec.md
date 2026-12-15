# clave-cierre Specification

**Estado**: implementado (sincronizado con R7 y la remediación F3b, 2026-12-15)

## Purpose

Clave operativa por entidad (`claves_operativas`): hasheada, nunca serializada ni guardada en claro, con intentos/lockout y auditoría fail-closed. La **taquilla no tiene clave propia**: el cierre de caja usa la clave activa del **ancestro más cercano** de su cadena (`agencia → grupo → banca → master → super_master`). Cada entidad gestiona únicamente su propia clave.

## Requirements

### Requirement: Almacenamiento hasheado

El sistema MUST persistir la clave en `claves_operativas` (`entidad_tipo`, `entidad_id`, `tipo`, `hash`, `activa`) con `Hash` (bcrypt/Argon2) y MUST NOT almacenar ni serializar la clave en claro (`hash` en `$hidden` del modelo). La columna legacy `users.clave_cierre` no es fuente de validación.

#### Scenario: Configuración guarda hash

- GIVEN una entidad operativa que configura su clave
- WHEN guarda la clave
- THEN se persiste un hash y nunca el texto plano

#### Scenario: Hash no serializado

- GIVEN una entidad con clave configurada
- WHEN se consulta su estado
- THEN la respuesta expone `configurada`/`origen`/`bloqueada_hasta` y nunca el hash

### Requirement: Formato de clave

La clave MUST ser un PIN de 4 a 8 dígitos numéricos; un formato inválido MUST responder 422.

#### Scenario: Formato inválido

- GIVEN una clave con menos de 4 dígitos o no numérica
- WHEN se configura
- THEN responde 422

### Requirement: Propiedad por entidad (self-only) y taquilla sin clave

Cada entidad (`super_master`, `master`, `banca`, `grupo`, `agencia`) MUST gestionar **solo su propia** clave vía `GET/PUT/DELETE /api/v1/entidades/{tipo}/{id}/clave-operativa` (y `POST .../reset`, `PATCH .../desactivar`). La **taquilla no tiene clave propia** y MUST recibir 422/403 al intentar gestionarla; nadie configura, resetea ni desactiva la clave de otra entidad.

#### Scenario: Banca gestiona su clave

- GIVEN un usuario banca con operador activo
- WHEN configura su propia clave
- THEN la clave queda activa para su entidad

#### Scenario: Taquilla no gestiona clave

- GIVEN un usuario taquilla
- WHEN intenta configurar la clave de su taquilla
- THEN responde 403 y no se crea fila de taquilla

#### Scenario: Entidad ajena

- GIVEN una entidad que intenta gestionar la clave de otra
- WHEN lo hace
- THEN responde 403

### Requirement: Resolución por ancestro para el cierre

`CierreService::validarClaveCierre` MUST resolver la primera clave activa de tipo `cierre_caja` en la cadena de ancestros de la taquilla (agencia → grupo → banca → master → super_master; sin agencia empieza en grupo). Si ningún ancestro tiene clave activa, MUST fallar (422). El actor MUST existir y la validación MUST usar `Hash::check`.

#### Scenario: Clave de la banca

- GIVEN la banca del grupo de la taquilla tiene clave activa
- WHEN el re-cierre valida la clave
- THEN la validación es correcta y el origen es la banca

#### Scenario: Clave de un ancestro superior

- GIVEN ningún ancestro cercano tiene clave y el super_master sí
- WHEN el re-cierre valida la clave
- THEN la validación usa la clave del super_master

#### Scenario: Sin clave en la cadena

- GIVEN ningún ancestro tiene clave activa
- WHEN se valida una clave
- THEN responde 422

#### Scenario: Clave incorrecta

- GIVEN una clave activa en un ancestro
- WHEN se valida una clave que no coincide
- THEN responde 422 y cuenta el intento fallido

### Requirement: Intentos y lockout

Los intentos fallidos MUST contarse por **usuario + taquilla + tipo** en `intentos_clave_operativa` (5 fallos → bloqueo 15 minutos), aunque la clave pertenezca a un ancestro. Un bloqueo activo MUST responder 423 con `bloqueada_hasta`. Una validación correcta MUST reiniciar el contador.

#### Scenario: Bloqueo tras cinco fallos

- GIVEN cinco intentos fallidos del mismo actor sobre la misma taquilla
- WHEN intenta validar de nuevo
- THEN responde 423 con `bloqueada_hasta`

#### Scenario: El intento fallido persiste

- GIVEN un intento fallido
- WHEN la auditoría del fallo no se puede escribir
- THEN la operación falla (500) y el intento fallido queda registrado

### Requirement: Auditoría fail-closed

Cada mutación (`clave_operativa.updated` / `.reset` / `.deactivated`) y cada validación (`clave_operativa.validated` / `clave_operativa.validation_failed` / `clave_operativa.blocked`) MUST escribirse con `critical()` (fail-closed, P0): si la auditoría falla, la operación no devuelve un resultado válido y las mutaciones revierten. Los eventos MUST incluir el motivo en mutaciones y nunca la clave ni el hash.

#### Scenario: Mutación sin motivo

- GIVEN un reset sin `reason_code`
- WHEN se envía
- THEN responde 422

#### Scenario: Fallo de auditoría en validación

- GIVEN una validación con la auditoría caída
- WHEN se procesa
- THEN responde 500 y no se emite `clave_operativa.validated`

### Requirement: Permisos y matriz

`manage_clave_cierre` MUST existir para `master`, `banca`, `grupo` y `agencia`; la taquilla no lo tiene (matriz 34/34/28/24/20/14). La fachada legacy `/usuarios/clave-cierre` MUST operar sobre la clave de la entidad del operador activo y no atender a taquilla.
