# Decisiones tomadas — Kernel

**Actualizado:** 2026-12-07.
**Regla de este archivo:** cada entrada registra la decisión, el contexto, las
consecuencias y la implementación. Una propuesta en análisis se marca como tal
y **no se implementa** hasta que pase a “Tomada”.

Las decisiones que siguen abiertas viven en
[`decisiones-pendientes.md`](decisiones-pendientes.md).

---

## D-01 — La autorización sigue el árbol actual; `created_by` queda como auditoría

**Estado:** **Tomada** (2026-12-07).
**Origen:** `decisiones-pendientes.md` D-01 (fusión de la antigua D-01 y D-10).
**Decisión:** la autorización de usuarios se decide exclusivamente por el
subárbol actual del actor. `created_by` queda como metadata/auditoría y no
concede ni niega acceso. Un master sin bancas ve un listado vacío (H2).

### 1. Ejemplo concreto: el usuario se mueve de árbol

Entidades iniciales:

| Entidad | Datos |
|---|---|
| Master M1 | `masters.id = 10` |
| Banca B1 | `bancas.id = 100`, `master_id = 10` |
| Grupo G1 | `grupos.id = 1000`, `banca_id = 100` |
| Usuario U | rol `grupo`, `grupo_id = 1000`, `banca_id = 100`, `created_by = M1` |

M1 crea a U. En ese momento M1 es ancestro de U:

```text
M1 → B1 → G1 → U
```

La gestión de U se permite por dos caminos:

1. **Subárbol:** U está en la cadena de M1.
2. **`created_by`:** `U.created_by = M1`.

Ahora se mueve B1 al master M2:

```text
antes:  M1 → B1 → G1 → U
después: M2 → B1 → G1 → U
```

Con el grant por `created_by`, M1 **sigue gestionando** a U aunque ya no sea su
ancestro. Sin el grant, M1 pierde el acceso y lo conservan M2, B1 y G1.

**¿Quién debería gestionar a U?** Si la regla de dominio es “la autorización
sigue el árbol actual”, la respuesta es M2/B1/G1. M1 conserva el registro
histórico (`created_by`), pero no la capacidad.

### 2. ¿Puede pasar después de un reseed?

Sí, si después del reseed se permite **mover** entidades o usuarios:

- `BancaController@update` permite cambiar `master_id`.
- `AgenciaController@update` permite cambiar `grupo_id`.
- Cualquier operación futura que mueva una banca, grupo, agencia o taquilla
  cambia la cadena de sus usuarios.

El reseed elimina filas viejas inconsistentes, pero **no congela el árbol**. Si
el producto permite movimientos, el escenario puede ocurrir con datos nuevos.

Lo que el reseed sí elimina:

- Usuarios creados por un actor que ya no existe o que quedaron con
  proyecciones inconsistentes.
- Datos legacy de Fase 2 con `users.*_id` que no corresponden a la entidad.

Lo que el reseed no elimina:

- Movimientos de entidades posteriores al reseed.
- Creaciones fuera del subárbol si alguna ruta se salta `canCreate`/`canAssign`.

**Creación cruzada:** en el flujo normal, un master/banca/grupo/agencia no puede
crear un usuario fuera de su subárbol; `UserPolicy::canCreate`/`canAssign` lo
bloquean. Un super_master puede crear en cualquier banca de su árbol, pero
sigue siendo ancestro. La creación cruzada solo sería posible si se salta la
validación o si un super_master crea en otro árbol (H10, que debe prohibirse).
Por eso el escenario realista es el **movimiento posterior**, no la creación.

### 3. Cambio de dominio: autorización por árbol actual, no por autoría

Hoy el dominio mezcla dos conceptos:

- **Pertenencia actual:** el usuario cuelga de una banca/grupo/agencia/taquilla.
- **Autoría histórica:** quién creó la fila (`created_by`).

La propuesta separa los conceptos:

| Concepto | Dónde vive | Uso |
|---|---|---|
| Pertenencia | `users.*_id` + cadena de entidades | Autorización (subárbol) |
| Autoría | `users.created_by` | Auditoría y trazabilidad |

Consecuencias:

1. **El acceso viaja con la entidad.** Si U se mueve de B1 a otra banca, los
   ancestros nuevos gestionan a U; los viejos dejan de hacerlo.
2. **Un master sin bancas no ve usuarios creados por él.** H2 se cumple:
   listado vacío, nunca global.
3. **No hay “creador eterno”.** Si el producto necesita que el creador conserve
   acceso, eso debe ser una **delegación explícita** (tabla/permiso con
   vigencia), no un efecto colateral de `created_by`.
4. **Las operaciones de movimiento son decisiones de negocio.** Mover una
   banca de master o una agencia de grupo cambia quién manda sobre sus
   usuarios. Debe ser una operación auditada y explícita.
5. **El kernel ya admite esta regla.** `PoliticaAlcance` no conoce
   `created_by`: decide con `Actor.raices` y el nodo del recurso. El cambio es
   en la policy de la app, no en el kernel.
6. **Si se quiere un “creador puede gestionar”**, se modela como capacidad
   explícita (por ejemplo, una delegación o un permiso), no como metadata. Eso
   sería una funcionalidad nueva, no una interpretación de `created_by`.

### 4. Implementación (pendiente)

- `UserPolicy::canManageTarget`: quitar el grant `target.created_by === actor.id`
  y el `or` del fallback. Decidir si se mantiene la denegación al propio creador
  (`target.id === actor.created_by`): con rangos estrictos suele ser redundante,
  porque el creador siempre tiene rango mayor; si se quiere conservar como regla
  explícita, se documenta.
- `AlcanceService::aplicarUsuariosDeMaster/Banca/Grupo/Agencia`: quitar
  `orWhere('created_by', $actor->id)`. Master sin bancas → `whereRaw('1=0')`.
- `GestionUsuariosTest`, `AlcanceJerarquicoUsuariosTest` y los tests de
  `created_by`: actualizar expectativas.
- Añadir tests:
  - actor crea un target en su subárbol → puede gestionarlo;
  - target movido a otro subárbol → el creador viejo no puede, el ancestro
    nuevo sí;
  - master sin bancas → listado vacío;
  - usuario creado por un actor fuera del subárbol (dato legacy) → no recibe
    grant automático.
- Reseed: seguro en pre-producción. No hay que remapear `created_by` para
  autorizar; solo se conserva para auditoría.

### 5. Admisión en el kernel

Sí. La regla “autorización por árbol actual” es exactamente la que implementa
`PoliticaAlcance`. Lo que el kernel **no** puede admitir sin un concepto nuevo
es “autorización por autoría histórica”: eso requeriría una entidad de
delegación/permiso explícita. La propuesta no cambia el kernel; alinea la app
con él.

**Confirmación:** aceptada el 2026-12-07. La autorización sigue el árbol
actual; `created_by` queda solo como auditoría. La implementación queda
pendiente: esta decisión no tocó código todavía.

---

## Consecuencias del principio aceptado (candidatas, no tomadas)

D-01 fija el principio: **la autorización sigue el árbol actual; la metadata no
concede acceso.** Por consecuencia lógica, estas decisiones quedan alineadas con
el mismo principio, pero **no se marcan como tomadas** todavía.

| ID | Por qué se deriva de D-01 | Estado |
|---|---|---|
| D-10 | H2/listado vacío: la antigua D-10 quedó absorbida en D-01 | Tomada por consecuencia (integrada en D-01) |
| D-02 | Si la autorización/visibilidad sigue el árbol, el super_master no puede conservar un bypass global sobre usuarios/bancas/auditoría | Pendiente; no marcada |
| D-03 | Tickets: la paridad global de agencia/super/sin rol contradice el árbol actual | Pendiente; no marcada |
| D-06 | Auditoría: cada nivel debería ver su subárbol, no `1=0` para banca/grupo/agencia/taquilla | Pendiente; no marcada |
| F2 | `bancas.master_id` NOT NULL: un árbol actual completo exige que toda banca tenga master | Precondición estructural; pendiente |

**No se derivan de D-01:** D-04/D-05 (producto/UI), D-07 (operación),
D-08 (CI), el borrado de operadores (ciclo de vida) y la clave de cierre
(regla de negocio).

---

## Otras decisiones que podrían resolverse en el mismo estilo

Además de las consecuencias de D-01, estas no están tomadas; se listan porque
el contexto de pre-producción (sin usuarios operativos, con reseed y respaldos)
reduce mucho su coste.

| ID | Decisión | Por qué es de este estilo | Qué falta decidir |
|---|---|---|---|
| D-07 | Re-seed de permisos en bases existentes | En pre-producción basta correr el seeder; no hay rol productivo que preservar | ¿Se documenta o se automatiza? |
| F2 | Borrado de usuarios operadores | Sin usuarios operativos, se puede elegir la semántica destino (desactivar) sin migración compleja | ¿A/B/C/D? |
| D-04 | Campos editables de la ficha de banca | Es una decisión de producto, no depende de datos históricos | ¿Contacto, configuración o ambos? |
| D-05 | Panel de autogestión de banca | Es UI; no hay datos que migrar | ¿API-only o UI? |
| D-08 | CI con trigger de PR | Decisión de proceso/coste, independiente de datos | ¿Se agrega `pull_request`? |

**No son de este estilo:** la regla de la clave de cierre (necesita definición
de negocio) y cualquier decisión que dependa de historia contable o de
comisiones ya devengadas.
