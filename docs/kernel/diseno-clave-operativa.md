# Diseño — Clave operativa por entidad (clave de cierre)

**Estado:** implementado en F3b-09 (2026-12-09); reajustado 2026-12-12.
**Objetivo:** la clave de cierre pertenece a una entidad operativa (super_master,
master, banca, grupo o agencia). La **taquilla no tiene clave propia**: el
cierre usa la clave activa del ancestro más cercano de su árbol.

## 1. Problema

La clave de cierre está parked. El modelo inicial era un PIN por banca, pero el
producto puede necesitar:

- un PIN por banca, grupo, agencia, master o super_master;
- **sin clave de taquilla**: la taquilla valida contra el ancestro más cercano
  con clave activa;
- cada entidad gestiona únicamente su propia clave; nadie configura la de otra.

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

### 2.2 Resolución para el cierre

`ClaveEfectiva::para(taquilla, cierre_caja)`:

1. construye la cadena de ancestros: agencia (si existe) → grupo → banca →
   master → super_master;
2. devuelve la primera entidad con clave activa del tipo `cierre_caja`;
3. si ninguna tiene clave, el re-cierre falla con 422;
4. la taquilla no se consulta: no puede tener clave propia.

La regla de precedencia vive en el kernel (`ResolutorClaveEfectiva`); la app
construye la cadena con `ParticipacionService::padreDe`, que ya resuelve la
taquilla legacy sin agencia usando el grupo como padre directo.

La gestión es **self-only**: cada entidad configura/resetea/desactiva solo su
propia clave. La taquilla queda fuera de la gestión y de la fachada del panel.

### 2.3 Validación

- comparar el secreto contra el hash del ancestro resuelto;
- contar intentos fallidos **por actor + taquilla + tipo** (la clave puede ser
  de la banca, pero el intento pertenece al cierre de esa taquilla);
- bloquear temporalmente al superar el máximo;
- auditar cada intento (éxito/fallo) sin guardar el secreto, registrando
  `taquilla_id`, `clave_entidad_tipo` y `clave_entidad_id`;
- el cierre exitoso incluye el dueño de la clave en `cierre.reclosed`;
- los fallos se auditan **fail-closed** fuera de la transacción que revierte:
  si la evidencia no se puede persistir, la operación responde 500.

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

- **Cierre de caja:** la taquilla valida su propia clave antes de cerrar.
- **PIN por grupo:** la banca define la clave de su grupo; el grupo puede
  definir la suya; cada taquilla usa únicamente su propia clave.
- **Clave por banca:** el master define/resetea la de la banca.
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

**Estado:** aprobado e implementado (F3b-09, 2026-12-09); reajustado por R7
(2026-12-12) y la remediación F3b (2026-12-15): la taquilla no tiene clave
propia y la evidencia de validación es fail-closed.

## A. Alcance por nivel

**Decisión (reajustada por R7):** la clave operativa puede definirse en
`super_master`, `master`, `banca`, `grupo` y `agencia`. La **taquilla no tiene
clave propia** ni puede gestionarla. La clave efectiva de una taquilla se
resuelve por la cadena actual, desde el ancestro más cercano hacia la raíz:

```text
agencia → grupo → banca → master → super_master
```

- La taquilla nunca define clave: el cierre usa la primera clave activa de la
  cadena de sus ancestros.
- El tipo de clave (`cierre_caja`, `operacion_sensible`, …) forma parte de la
  búsqueda: una clave de un tipo no sirve para otro.
- Un nivel sin clave no bloquea la búsqueda; se salta al siguiente ancestro.
- Si ningún ancestro tiene clave del tipo pedido, la operación que la requiere
  falla con “No hay una clave operativa configurada”.
- El lockout se cuenta por actor + taquilla + tipo, aunque la clave pertenezca
  a un ancestro.

**Alternativa descartada:** clave propia por taquilla (modelo inicial de la
propuesta). Se descarta porque el cierre debe usar la clave del ancestro más
cercano (R7).

## B. Administración

- Cada entidad gestiona **solo su propia clave** (self-only).
- La taquilla no tiene clave y no puede gestionarla.
- Nadie resetea/desactiva la clave de otra entidad.
- La autorización fina es la entidad del operador activo; no se guarda un
  `parent_id` de clave.

**Permisos:** `manage_clave_cierre` se mantiene en master, banca, grupo y
agencia; se **retira de taquilla**. `super_master` sigue por bypass. La matriz
queda 34/28/24/21/14 (master/banca/grupo/agencia/taquilla; catálogo 34).

## C. Intentos y bloqueo

**Propuesta:** máximo **5 intentos fallidos** y bloqueo de **15 minutos**, por
**usuario + taquilla + tipo**. Aunque la clave pertenezca a la banca, el
contador se aísla por la taquilla que se está cerrando: un fallo en T1 no
bloquea T2 para el mismo usuario. La auditoría registra el dueño de la clave.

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

**Auditoría:** cada validación emite un evento **P0 fail-closed**
(`clave_operativa.validated` / `clave_operativa.validation_failed` /
`clave_operativa.blocked`) con actor, entidad, tipo y resultado, nunca la clave
ni el hash; si la auditoría no se puede escribir, la operación falla. El
intento fallido queda registrado en `intentos_clave_operativa` aunque la
auditoría falle. Los eventos no contienen `clave`, `hash` ni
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

**Propuesta:** cada entidad puede resetear **su propia** clave:

1. valida que la entidad objetivo es la del operador activo;
2. prohíbe targets `taquilla`;
3. elimina la clave propia (no crea una temporal);
4. exige `reason_code`/`reason_text`;
5. audita P0 `clave_operativa.reset` con antes/después (sin hash).

Ningún ancestro resetea la clave de un descendiente.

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
- La clave efectiva no se materializa: se consulta la fila de la entidad.
- Si la clave propia se desactiva (`activa=false`) o se resetea, no hay clave:
  no se hereda la de un ancestro.

## I. API propuesta

```text
GET    /api/v1/entidades/{tipo}/{id}/clave-operativa?tipo=cierre_caja
PUT    /api/v1/entidades/{tipo}/{id}/clave-operativa
POST   /api/v1/entidades/{tipo}/{id}/clave-operativa/validar
POST   /api/v1/entidades/{tipo}/{id}/clave-operativa/reset
```

- `GET`: `{tipo, entidad, configurada, origen: "propia"|null, bloqueada_hasta}`.
- `PUT`: `{clave_actual?, clave_nueva, confirmacion (UI-only), reason_code?, reason_text?}`.
  - Si la entidad ya tiene clave propia, `clave_actual` es obligatoria.
  - `confirmacion` no se envía al servidor (igual que la clave actual).
- `POST validar`: `{clave}` → `{valida: true, origen}` o 422/423.
- `POST reset`: `{reason_code, reason_text}`; solo ancestro o la propia entidad.

## J. Kernel vs app

**Kernel puro:**

- `TipoClave` (enum), `FormatoClave`, `PoliticaIntentosClave`;
- `ResolutorClaveEfectiva` (precedencia sobre la cadena de ancestros);
- tests puros de precedencia, intentos y bloqueo.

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

# Corrección 2026-12-12 — la taquilla usa la clave de un ancestro

La corrección 2026-12-09 (clave propia de la taquilla) queda **superada**. La
regla vigente es:

- La **taquilla no tiene clave propia**.
- El cierre resuelve la clave activa del **ancestro más cercano**:
  `agencia → grupo → banca → master → super_master`.
- Si la taquilla no tiene agencia (legacy), la cadena empieza en el grupo.
- Cada entidad gestiona **solo su propia** clave; nadie configura la de otra.
- La taquilla no puede configurar, resetear ni desactivar claves.
- El lockout se cuenta por **actor + taquilla + tipo**, aunque la clave sea de
  la banca.
- La auditoría registra el dueño de la clave (`clave_entidad_tipo/id`) junto
  con la taquilla cerrada.

Ejemplo:

```text
Banca B define su clave.
Taquilla T1 (bajo B) re-cierra con la clave de B.
Auditoría: taquilla_id = T1, clave_entidad_tipo = banca, clave_entidad_id = B.
Si T1 falla 5 veces, se bloquea T1 para ese usuario; T2 sigue operable.
```

### Impacto en el código

- Kernel: `ResolutorClaveEfectiva` decide la precedencia sobre la cadena.
- `ClaveOperativaService::claveEfectivaParaCierre()` / `validarParaCierre()`
  resuelven y validan contra el ancestro; `efectiva()` sigue siendo la clave
  propia para la gestión.
- `CierreService::validarClaveCierre()` devuelve el origen y enriquece
  `cierre.reclosed` y los eventos de validación con el dueño de la clave.
- `PUT`/`reset`/`desactivar` son self-only y rechazan targets `taquilla`.
- La fachada `/usuarios/clave-cierre` no atiende a taquilla (403).

### Migración de claves existentes

- `users.clave_cierre` se migra a la clave de la entidad del operador
  (migración 2026-12-10).
- Las claves de cierre que ya existan en `claves_operativas` con
  `entidad_tipo='taquilla'` se mueven al ancestro más cercano sin clave activa
  y la fila de taquilla queda inactiva (migración 2026-12-12).
- En una base nueva no hay filas y la migración es un no-op.
