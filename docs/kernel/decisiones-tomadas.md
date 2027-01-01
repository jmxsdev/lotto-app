# Decisiones tomadas — Kernel

**Actualizado:** 2026-12-12.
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

## D-02 — Super_master limitado a su árbol

**Estado:** Tomada (2026-12-07), por consecuencia de D-01.
**Decisión:** el super_master no conserva un bypass global. La gestión y la
visibilidad de usuarios, bancas y auditoría se limitan a su árbol. Se elimina
el `isSuperMaster()` temprano de `UserPolicy` y los listados globales.
**Consecuencias:** con un solo super no cambia lo visible; con varios, H10
queda completo. `SuperBancaScopeTest` y los fixtures de dos árboles se
actualizan. Un super sin operador activo ve y gestiona nada (fail-closed).
**Implementación:** F3b-01, PR #132.

---

## D-03 — Tickets siguen el árbol actual

**Estado:** Tomada (2026-12-07), por consecuencia de D-01.
**Decisión:** `ticketVisible` y `applyToTickets` usan el árbol actual para
agencia y super_master; `sinRol` se deniega. `TicketController::show` deja de
tener paridad global.
**Consecuencias:** agencia solo ve tickets de su agencia; super solo de su
árbol; sin rol 403. Los tests de contrato de tickets se actualizan.
**Implementación:** F3b-02, PR #133.

---

## D-04 — Configuración heredada por árbol

**Estado:** Tomada (2026-12-07).
**Decisión:** cada entidad gestiona su configuración dentro de los parámetros
del padre, con herencia y overrides. Modos: `subset` (monedas), `ceiling`
(vigencia, tiempo, máximos) y `floor` (mínimos).

Reglas cerradas:

- **`max_ventas_totales_bs`:** se define por juego. El global de la entidad es
  una **configuración masiva por defecto** para todos sus juegos: al definir el
  global, todos los juegos quedan con ese valor. Si la entidad edita un juego
  específico, ese juego usa su valor propio (puede ser mayor o menor que el
  global) y los demás conservan el global. El único techo es el límite efectivo
  del padre: tanto el global como el override deben ser ≤ padre. No se suman.
- **Sin `parent_id`:** las filas de configuración no guardan un id de padre ni
  copian valores. El valor efectivo se resuelve por la **cadena actual** de la
  entidad. Si una entidad se mueve a otro subárbol, se recalcula contra el nuevo
  padre y se aplica la misma política B (advertencia/auditoría) si hay overrides
  inválidos. Nunca conserva las leyes del árbol anterior.
- **Límites por juego:** por juego y por moneda (BS/USD):
  `monto_minimo`, `monto_maximo`, `participacion` y `limite_tiempo`.
  `porcentaje_pago`, `fraccion` y comisiones quedan para el módulo de
  comisiones.
- **Vigencia:** `vigencia_premios` se mantiene como parámetro de entidad
  (días), con herencia y techo del padre.
- **Contador de ventas:** opción A (entidad + juego + moneda). La venta de una
  taquilla suma al contador de la entidad y se valida contra el límite efectivo
  de cada ancestro.
- **Participación de ganancias:** el campo `participacion` de `juego_limites`
  es un dato legacy por juego; la participación de ganancias (suma cero, árbol
  padre→hijo) es un módulo separado (D-13).
- **Período:** acumulado. No se reinicia por día, mes ni cierre; al alcanzar el
  máximo acumulado del juego, no se venden más jugadas de ese juego.
- **Niveles:** super/master/banca/grupo configuran monedas y vigencia;
  agencia/taquilla solo tiempo de eliminación y máximo de ventas. Los límites
  por juego se mantienen en banca/grupo/taquilla.
- **Cambio de padre:** cascada B. Al bajar, los hijos que queden por encima se
  ajustan al nuevo límite; al subir, se mantienen los overrides de los hijos.
  Antes de aplicar se muestra la lista de entidades afectadas; cada cambio se
  audita y todo corre en una transacción.
- **Padre edita hijo:** un ancestro puede editar el override de un descendiente
  dentro de su propio límite; el hijo se autorregula dentro del límite del
  padre; el hijo no edita al padre.
- **Contacto/fiscal:** es independiente de la configuración heredada; ver D-11.

**Implementación:** parcial en F3b-05/06 (#129/#130).
**Corrección 2026-12-09:** no existe un máximo global de entidad; los límites
son por juego y moneda. La acción “aplicar a todos los juegos” es una escritura
masiva fila por fila, no un valor global. `juego_limites` es la fuente; ver
[`diseno-configuracion-heredada.md`](diseno-configuracion-heredada.md) §13.
**Detalle:** [`diseno-configuracion-heredada.md`](diseno-configuracion-heredada.md).

---

## D-05 — Panel “Mi entidad”

**Estado:** Tomada (2026-12-08).
**Decisión:** panel reutilizable para banca, grupo, agencia y taquilla (banca
como primer caso), con dos pestañas:

- **Ficha:** contacto/fiscal de D-11.
- **Configuración:** valores efectivos y overrides de D-04.
- **Participación:** asignar porcentajes a los hijos directos, ver disponible y
  retenido (cuando D-13 cierre).

La identidad (`code`, `master_id`/`banca_id`/`grupo_id`/`agencia_id`, `active`)
queda de solo lectura. La configuración muestra el origen (propio/heredado) y el
techo del padre. Los cambios con hijos usan la cascada B: advertencia, lista de
entidades afectadas y auditoría.

**Implementación:** F3b-08/11 (#126–#134): panel “Mi entidad” y pestaña de
participación.

---

## D-11 — Ficha de contacto y fiscal

**Estado:** Tomada (2026-12-07).
**Decisión:** módulo puro en `Lotto\Kernel\Entidades` con:

- `FichaContacto`: email, teléfono, dirección, estado, municipio.
- `FichaFiscal`: RIF, razón social, dirección fiscal, país, régimen
  (campo opcional por ahora; los valores se definen después).
- `PerfilEntidad`: nombre, código, contacto, fiscal.
- `ValidadorFicha`: RIF, email, teléfono y campos requeridos.

La ficha **no se hereda**: cada entidad tiene la suya. Si se necesitan más
campos, se agregan al kernel. Los límites por juego no son parte de este módulo;
viven en la configuración (D-04).

**Implementación:** F3b-04/04b (#127/#131): módulo kernel, validador, API y
panel.
**Detalle:** [`diseno-ficha-entidad.md`](diseno-ficha-entidad.md).

---

## D-06 — Auditoría por nivel

**Estado:** Tomada (2026-12-07), por consecuencia de D-01.
**Decisión:** cada nivel ve los eventos de su subárbol. Se filtran por
`banca_id`/`grupo_id`/`agencia_id`/`taquilla_id`; super_master queda acotado a
su árbol por D-02.
**Consecuencias:** banca/grupo/agencia/taquilla dejan de recibir `1=0`;
`AuditoriaLecturaTest` y los índices de consulta se revisan.
**Implementación:** F3b-03, PR #134.

---

## D-07 — Sincronización de permisos

**Estado:** Tomada (2026-12-08).
**Decisión:** se mantiene el seeder como fuente de verdad y se agrega un comando
idempotente `permissions:sync` que:

- lee `PerfilLoteria`;
- sincroniza los permisos por rol;
- limpia la caché de Spatie;
- reporta el conteo por rol.

El seeder queda para bases frescas/CI; el comando para bases existentes. Ambos
deben producir la misma matriz.

**Implementación:** F3b-07 (#128): catálogo de 34 permisos; matriz de banca de
28; comando idempotente con limpieza de caché.

---

## D-08 — Gate local y suite completa

**Estado:** Tomada (2026-12-08).
**Decisión:** no se agrega trigger de CI por PR ahora. El flujo es:

1. cambios locales;
2. tests locales del parche de Fase 3 (suite específica + tests nuevos);
3. al terminar el parche de F3 y antes de iniciar F3b, suite completa
   (Paratest + kernel).

El trigger de CI por PR queda diferido.

**Implementación:** pendiente (workflow/documentación).

---

## F2-01 — `bancas.master_id` NOT NULL

**Estado:** Tomada (2026-12-07).
**Decisión:** toda banca tiene un master. Desaparece el flujo "Sin
master"/desvincular banca; el alta exige `master_id` y la cadena siempre está
completa.
**Consecuencias:** migración a NOT NULL y backfill/reseed;
`BancaController@store` exige master; `ResolverNodo::paraBanca` no necesita el
caso incompleto; `BancaMasterIdTest` y fixtures se actualizan.
**Implementación:** hecha. Migración nueva
`2026_12_17_000001_make_bancas_master_id_not_nullable` (NOT NULL + FK a
`masters` con `RESTRICT`; `down()` restaura nullable + `SET NULL`; aborta si
quedan bancas sin master). `BancaController@store` exige master efectivo (422
sobre `master_id` si el creador master no tiene entidad asociada) y el update
rechaza `master_id: null` con 422 sin tocar la banca.
`MovimientoEntidadService::moverBanca` ya no acepta destino nulo;
`agencias:backfill` perdió la sección que asignaba masters; los fixtures que
persistían bancas sin master ahora cuelgan de un árbol ajeno al del actor.

---

## F2-a — Borrado de usuarios operadores

**Estado:** Tomada (2026-12-08).
**Decisión:** opción B: desactivar usuario y operador (`active=false`),
conservar la entidad y el historial, y auditar. `DELETE /users` cambia de
semántica para usuarios que son operadores.

**Desactivación en cascada (general):** al desactivar una entidad se desactiva
todo su subárbol, como una poda. Al reactivarla, se reactivan los descendientes
que fueron desactivados por esa poda; los que ya estaban inactivos por decisión
propia no se reactivan. Aplica a cualquier entidad con hijos, no solo al master.
El sistema debe distinguir “desactivado por ancestro” de “desactivado por
decisión propia” (marca o campo de origen) y auditar ambos casos.

**Implementación:** F4.

---

## D-12 — Clave operativa por entidad (la taquilla usa la del ancestro)

**Estado:** Tomada (2026-12-08); corregida 2026-12-09 y reajustada 2026-12-12.
**Decisión:** la clave de cierre pertenece a una entidad operativa
(super_master, master, banca, grupo o agencia). La **taquilla no tiene clave
propia**:

- el cierre de una taquilla usa la clave activa del **ancestro más cercano**:
  agencia → grupo → banca → master → super_master (sin agencia, empieza en
  grupo);
- cada entidad gestiona **solo su propia** clave; nadie configura la de otra;
- la taquilla no puede configurar, resetear ni desactivar claves;
- se guarda hasheada, con intentos/lockout por **actor + taquilla + tipo**;
- el cierre audita `taquilla_id` y `clave_entidad_tipo/id` junto al actor;
- sirve para cierre de caja y futuras operaciones sensibles.

**Intentos:** 5 fallos / 15 min por usuario + taquilla + tipo.
**Formato:** PIN 4–8; hash bcrypt/Argon2.
**Permisos:** `manage_clave_cierre` en master/banca/grupo/agencia; retirado de
taquilla (matriz 34/34/28/24/21/14).
**Migración:** `users.clave_cierre` → clave de la entidad del operador; las
claves de taquilla en `claves_operativas` se mueven al ancestro más cercano sin
clave y quedan inactivas. La fachada `/usuarios/clave-cierre` opera sobre la
clave propia de la entidad y no atiende a taquilla.

**Diseño:** [`diseno-clave-operativa.md`](diseno-clave-operativa.md).
**Implementación:** F3b-09 (aprobado 2026-12-09).

---

## Pendientes

No quedan decisiones de negocio abiertas. D-02 a D-07, D-11, D-12 y D-13
quedaron implementadas en F3b. Quedan deudas de F4 (F2-01, F2-a, F2-b) y el
trigger de CI (D-08). La deuda A13 (`max_ventas_totales` en el catálogo
kernel) quedó resuelta en la remediación F3b (2026-12-15). Ver
[`decisiones-pendientes.md`](decisiones-pendientes.md).
