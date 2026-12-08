# Diseño — Clave operativa heredada (clave de cierre)

**Estado:** D-12 tomada en principio (2026-12-08); diseño de detalle pendiente.
**Objetivo:** abstraer la clave de cierre para que cualquier entidad padre/hijo
pueda tener una clave operativa, con herencia desde el ancestro más cercano.
**No implementado.**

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
