# Diseño — Clave operativa heredada (clave de cierre)

**Estado:** implementado en F3b-09 (2026-12-09), con la corrección de no herencia.
**Objetivo:** abstraer la clave de cierre para que cualquier entidad padre/hijo
pueda tener una clave operativa propia. La corrección 2026-12-09 retira la
herencia: la clave pertenece a la entidad que la usa y la define un superior.

## 1. Problema

La clave de cierre está parked. El modelo inicial era un PIN por banca, pero el
producto puede necesitar:

- un PIN por grupo administrado por la banca;
- una clave por taquilla;
- herencia: el hijo usa la clave del padre más cercano si no define la suya;
- eventualmente, una regla “hacia arriba” (a definir).

No queremos atar la clave a una entidad o a un `parent_id` específico. Debe
resolverse por la cadena actual, igual que D-01/D-04.

## 2. Modelo propuesto

### 2.1 Clave operativa

```text
ClaveOperativa
  - entidad_tipo / entidad_id   (dueña de la clave)
  - tipo                        (cierre_caja | grupo | otra)
  - hash                        (Argon2/bcrypt; nunca plaintext)
  - activa
  - intentos_fallidos
  - bloqueada_hasta
  - created_by / updated_by
  - timestamps
```

### 2.2 Herencia

`ClaveEfectiva::para(entidad, tipo)`:

1. busca una clave activa propia de la entidad;
2. si no existe, sube por la cadena actual hasta el primer ancestro con clave
   activa del mismo tipo;
3. si no hay ninguna, no hay clave efectiva (la operación que la requiera
   falla o usa el default del producto).

Un hijo puede definir su propia clave y reemplazar la heredada. Un ancestro
puede resetear la clave de un descendiente con auditoría.

**Hacia arriba:** la herencia natural es hacia abajo (padre → hijo). Si el padre
debe validar con la clave del hijo, o el hijo administrar la clave del padre,
eso requiere una regla explícita; queda abierto.

### 2.3 Validación

- comparar el secreto contra el hash;
- contar intentos fallidos;
- bloquear temporalmente al superar el máximo;
- auditar cada intento (éxito/fallo) sin guardar el secreto;
- reset por ancestro con motivo y auditoría.

### 2.4 API

```text
PUT  /api/v1/entidades/{tipo}/{id}/clave-operativa
POST /api/v1/entidades/{tipo}/{id}/clave-operativa/validar
POST /api/v1/entidades/{tipo}/{id}/clave-operativa/reset   (ancestro)
```

Autorización: `PoliticaAlcance` + D-01. La entidad puede gestionar su clave; un
ancestro puede resetear la de un descendiente; un hijo no edita al padre.

### 2.5 Kernel vs app

- **Kernel puro:** `ClaveOperativa`, `ClaveEfectiva`, `ValidadorClave` (hash,
  intentos, bloqueo) sin Laravel/DB.
- **App/`kernel-laravel`:** tabla, repositorio, hashing, auditoría.

## 3. Casos de uso

- **Cierre de caja:** la taquilla valida la clave efectiva antes de cerrar.
- **PIN por grupo:** la banca define una clave para su grupo; el grupo puede
  definir la suya; las taquillas heredan la más cercana.
- **Clave por banca:** el master define/resetea; la banca usa.
- **Futuras claves operativas:** el mismo módulo sirve para otras operaciones
  sensibles.

## 4. Preguntas abiertas

1. **“Hacia arriba”:** ¿el padre valida con la clave del hijo, o el hijo puede
   administrar la del padre? La herencia hacia abajo es la natural.
2. **Alcance:** ¿la clave de cierre se configura por banca, grupo, taquilla o
   todos?
3. **Intentos/lockout:** ¿cuántos intentos y cuánto dura el bloqueo?
4. **Exigencia:** ¿siempre se exige o solo cuando hay diferencias de caja?
5. **Reset:** ¿lo hace el ancestro inmediato o cualquier ancestro con permiso?
6. **Formato:** PIN numérico, password o llave física.

---

# Decisiones de diseño propuestas (2026-12-08)

**Estado:** propuesta completa, pendiente de aprobación. No implementado.

Estas decisiones cierran las preguntas abiertas de la sección 4. Se presentan
como recomendación; ninguna se considera tomada hasta la aprobación.

## A. Alcance por nivel

**Propuesta:** la clave operativa puede definirse en **cualquier nivel de
negocio**: `super_master`, `master`, `banca`, `grupo`, `agencia` y `taquilla`.
La clave efectiva de una entidad se resuelve por la cadena actual, desde la
entidad hacia la raíz:

```text
taquilla → agencia → grupo → banca → master → super_master
```

- Si la taquilla define su clave, esa gana.
- Si no, usa la de su agencia; si tampoco, la del grupo; y así hasta el super.
- El tipo de clave (`cierre_caja`, `operacion_sensible`, …) forma parte de la
  búsqueda: una clave de un tipo no sirve para otro.
- Un nivel sin clave no bloquea la búsqueda; se salta al siguiente ancestro.
- Si ningún ancestro tiene clave del tipo pedido, la operación que la requiere
  falla con “No hay una clave operativa configurada”.

**Alternativa descartada:** limitar la clave a banca/grupo/taquilla. Se
descarta porque D-12 pide que cualquier entidad padre/hijo pueda tenerla y
porque master/super también operan.

## B. Herencia y administración

- Herencia **solo hacia abajo**. No hay herencia hijo → padre.
- El hijo puede definir su propia clave y reemplaza la heredada.
- Un ancestro dentro del árbol puede **resetear** la clave de un descendiente;
  el reset elimina la clave propia y el descendiente vuelve a heredar.
- El hijo no edita ni resetea la clave del padre.
- La autorización usa `PoliticaAlcance`/`AlcanceService`; no se guarda un
  `parent_id` de clave.

**Permisos:** se extiende `manage_clave_cierre` a `grupo`, `agencia` y
`taquilla` (hoy solo `master` y `banca`). `super_master` sigue por bypass.
Cada entidad gestiona su propia clave; un ancestro con el permiso puede
resetear la de un descendiente. La matriz se actualiza en el seeder y
`permissions:sync`.

## C. Intentos y bloqueo

**Propuesta:** máximo **5 intentos fallidos** y bloqueo de **15 minutos**, por
**usuario + entidad + tipo**. No se bloquea la entidad completa: un usuario no
puede dejar sin clave a todos los operadores de una taquilla.

- Tabla `intentos_clave_operativa`:
  `user_id`, `entidad_tipo`, `entidad_id`, `tipo`, `intentos_fallidos`,
  `bloqueada_hasta`, `updated_at`.
- En cada validación:
  - si `bloqueada_hasta > now`: 423 con `bloqueada_hasta`;
  - si la clave coincide: resetear contador y bloqueo;
  - si falla: incrementar; al llegar a 5, fijar `bloqueada_hasta = now + 15m`.
- El hash de la clave **no** guarda intentos; el contador es por actor.
- Los umbrales viven en el kernel como política configurable
  (`PoliticaIntentosClave`), con 5/15 como default.

**Auditoría:** cada intento emite un evento P1
(`clave_operativa.validation_failed` / `_succeeded`) con actor, entidad, tipo y
resultado, nunca la clave ni el hash. El bloqueo emite P0
(`clave_operativa.locked`). Los eventos no contienen `clave`, `hash` ni
`clave_actual`/`clave_nueva`.

## D. Exigencia

La clave **no se exige siempre**. Cada operación declara si requiere clave y de
qué tipo:

```php
interface OperacionConClave
{
    public function tipoClave(): TipoClave;
}
```

- Primer caso: **re-cierre de caja** (`cierre_caja`).
- Operaciones futuras: anulación fuera de ventana, ajustes de límites,
  desactivación de entidades, etc.
- Una operación sin `tipoClave` no consulta el módulo.
- Si el tipo está declarado y no hay clave efectiva, la operación falla con
  error de dominio (no 500).

## E. Reset

**Propuesta:** cualquier ancestro con `manage_clave_cierre` dentro de su árbol
puede resetear la clave de un descendiente. El reset:

1. valida que el descendiente está en el subárbol del actor;
2. elimina la clave propia del descendiente (no crea una temporal);
3. deja que el descendiente herede la clave del ancestro más cercano;
4. exige `reason_code`/`reason_text`;
5. audita P0 `clave_operativa.reset` con antes/después (sin hash).

El reset del **propio** nivel también se permite (equivale a “volver a
heredar”).

## F. Formato y hash

- **PIN numérico de 4 a 8 dígitos** por defecto, igual que la clave de cierre
  actual.
- El tipo de clave puede declarar otro formato en el futuro (password, llave
  física); el kernel lo modela como `FormatoClave`.
- Hash con `Hash::make`/`Hash::check` (bcrypt por defecto; Argon2id si se
  configura). Nunca se guarda ni se devuelve en claro.
- La API solo expone `configurada: bool` y, si aplica, el origen.

## G. Migración desde `users.clave_cierre`

La clave actual es **por usuario** (`users.clave_cierre`). El modelo nuevo es
**por entidad**. Migración propuesta:

1. Para cada usuario con `clave_cierre` no nulo, resolver su entidad operadora
   (`operador.entidad`); si no tiene operador, usar su vínculo
   (`banca_id`/`grupo_id`/`agencia_id`/`taquilla_id`).
2. Copiar el hash a `claves_operativas` para esa entidad y tipo `cierre_caja`.
3. Si dos usuarios de la misma entidad tienen claves distintas, gana la del
   `updated_at` más reciente; el resto se descarta con un evento de migración.
4. `CierreService::validarClaveCierre()` pasa a resolver
   `ClaveEfectiva::para(taquilla, cierre_caja)` y valida contra esa clave; deja
   de buscar candidatos usuario por usuario.
5. `users.clave_cierre` queda como columna legacy de solo lectura durante la
   transición; se elimina en F4 tras verificar que no quedan lecturas.

**Compatibilidad:** `GET/PUT /api/v1/usuarios/clave-cierre` se mantiene como
fachada:

- `GET`: devuelve el estado de la clave efectiva de la entidad del usuario.
- `PUT`: actualiza la clave de la entidad del usuario si puede gestionarla; si
  no, 403.
- La página actual del panel sigue funcionando; el texto se ajusta a “clave de
  tu entidad”.

## H. Modelo de datos

```text
claves_operativas
  id
  entidad_tipo / entidad_id
  tipo                 (cierre_caja | ...)
  hash
  activa
  created_by / updated_by
  timestamps
  unique(entidad_tipo, entidad_id, tipo)

intentos_clave_operativa
  id
  user_id
  entidad_tipo / entidad_id
  tipo
  intentos_fallidos
  bloqueada_hasta
  timestamps
  unique(user_id, entidad_tipo, entidad_id, tipo)
```

- El hash nunca se serializa.
- La clave efectiva no se materializa: se resuelve por la cadena actual, igual
  que D-04. Si una entidad se mueve, la herencia se recalcula.
- Si la clave propia se desactiva (`activa=false`), se salta al ancestro.

## I. API propuesta

```text
GET    /api/v1/entidades/{tipo}/{id}/clave-operativa?tipo=cierre_caja
PUT    /api/v1/entidades/{tipo}/{id}/clave-operativa
POST   /api/v1/entidades/{tipo}/{id}/clave-operativa/validar
POST   /api/v1/entidades/{tipo}/{id}/clave-operativa/reset
```

- `GET`: `{tipo, entidad, configurada, origen: "propia"|"heredada:{tipo}:{id}"|null, bloqueada_hasta}`.
- `PUT`: `{clave_actual?, clave_nueva, confirmacion (UI-only), reason_code?, reason_text?}`.
  - Si la entidad ya tiene clave propia, `clave_actual` es obligatoria.
  - `confirmacion` no se envía al servidor (igual que la clave actual).
- `POST validar`: `{clave}` → `{valida: true, origen}` o 422/423.
- `POST reset`: `{reason_code, reason_text}`; solo ancestro o la propia entidad.

## J. Kernel vs app

**Kernel puro:**

- `TipoClave` (enum), `FormatoClave`, `PoliticaIntentosClave`;
- `ClaveEfectiva` (resuelve la cadena de claves de una entidad);
- `ResultadoValidacionClave` (válida / incorrecta / bloqueada / sin clave);
- tests puros de herencia, reset, intentos y bloqueo.

**App:**

- modelo/tabla `claves_operativas` e `intentos_clave_operativa`;
- hashing, repositorio, auditoría;
- adaptador de `CierreService`.

## K. Preguntas que se mantienen para aprobación

1. ¿La clave aplica a los seis niveles o solo de master hacia abajo?
   **Recomendado:** seis niveles.
2. ¿5 intentos / 15 minutos, por usuario+entidad+tipo? **Recomendado:** sí.
3. ¿El reset lo hace cualquier ancestro con permiso o solo el padre inmediato?
   **Recomendado:** cualquier ancestro con `manage_clave_cierre` en su árbol.
4. ¿Se migra `users.clave_cierre` a la entidad y se elimina en F4?
   **Recomendado:** sí.
5. ¿Formato PIN 4–8 por defecto? **Recomendado:** sí, configurable por tipo.
6. ¿La clave se exige solo en operaciones declaradas? **Recomendado:** sí.

---

# Corrección 2026-12-09 — la clave no es heredable

La clave operativa **no se hereda** de la agencia/grupo/banca. El modelo
correcto es:

- La clave pertenece a la **taquilla** (o a la entidad concreta que la usa).
- La define una **entidad superior** para su taquilla asociada; la taquilla no
  crea su propia clave.
- La taquilla valida contra **su propia clave**. Si no tiene fila activa, no
  hay clave y la operación que la requiera falla; no sube a buscar la del
  padre.
- Un padre/ancestro puede **borrar** la clave de su hijo (`reset`) o
  **desactivarla** (`activa = false`).
- No hay `ClaveEfectiva` por cadena ni herencia padre → hijo.

Ejemplo:

```text
Agencia A1 define la clave de la taquilla T1.
T1 valida con la clave de T1.
Si T1 no tiene clave, no usa la de A1: no hay clave.
A1 (o un ancestro con permiso) puede borrar o desactivar la clave de T1.
```

La tabla `claves_operativas` sigue siendo por `entidad_tipo`/`entidad_id`; la
fila de la taquilla es la que se usa. `created_by` registra qué entidad superior
la definió.

### Impacto en el código ya implementado

- `ClaveOperativaService::efectiva()` solo consulta la clave propia; no recorre
  la cadena.
- `ClaveOperativaService` ya no depende de `ParticipacionService` para la
  herencia.
- Se agregó `PATCH /entidades/{tipo}/{id}/clave-operativa/desactivar`.
- `PUT`/`reset`/`desactivar` requieren que el actor pueda gestionar la entidad
  (el padre o un ancestro); la taquilla no edita su propia clave.
- La integración con `CierreService` debe usar la clave de la taquilla, no la
  de un usuario ni la de un ancestro.

### Migración de `users.clave_cierre`

La clave vieja era por usuario. La nueva es por taquilla. La migración debe
copiar la clave del usuario de taquilla a su taquilla; las claves de
banca/master/super no se usan para la taquilla y quedan como legacy hasta F4.
