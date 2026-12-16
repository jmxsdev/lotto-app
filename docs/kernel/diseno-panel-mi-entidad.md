# Diseño — Panel “Mi entidad” (F3b-08)

**Estado:** implementado (F3b-08) y reforzado en la remediación F3b
(2026-12-15): pestaña de límites embebida con `% Participación` en solo
lectura, historial/inactivo/modo lectura/detalle 422 en Participación, `?tab=`
sincronizado y auditoría de perfil solo de campos cambiados con PII redactada.
**Decisiones:** D-05 (panel), D-11 (ficha), D-04 (configuración), D-06 (auditoría).

## 1. Objetivo

Dar a cada entidad operativa una página de autogestión donde pueda:

1. ver su identidad (solo lectura);
2. editar su ficha de contacto/fiscal (D-11);
3. ver y editar su configuración heredada dentro del límite del padre
   (D-04);
4. ver su participación y asignar porcentajes a sus hijos directos cuando
   D-13 esté implementado (F3b-11).

## 2. Alcance y roles

| Rol | Dónde vive el panel | Pestañas |
|---|---|---|
| `super_master` | `panel/` (admin) | Ficha, Configuración, Participación |
| `master` | `panel/` (admin) | Ficha, Configuración, Participación |
| `banca` | `panel/` (admin) | Ficha, Configuración, Participación |
| `grupo` | `panel/` (admin) | Ficha, Configuración, Participación |
| `agencia` | `panel/` (admin) | Ficha, Configuración, Participación |
| `taquilla` | gestión desde el panel admin (página de taquilla) | Sin “Mi entidad” propia |

- **Regla de producto:** todos los roles que pueden iniciar sesión en el panel
  admin tienen “Mi entidad”. `taquilla` es la única que no entra al panel; su
  ficha y configuración las gestiona su padre (agencia/grupo/banca) desde la
  página de taquilla del panel admin.
- Esto **amplía** el alcance literal de D-05 (que listaba banca/grupo/agencia/
  taquilla) para incluir a `super_master` y `master`. Se registra como ajuste
  de D-05.
- La API es la misma para los seis tipos; solo cambia el contenedor.
- El primer caso implementado sigue siendo **banca**, pero la página se diseña
  genérica desde el inicio.

## 3. Navegación y ruta

- Nueva página `panel/src/pages/mi-entidad.astro`.
- En `AdminLayout.astro`, agregar el enlace “Mi entidad” para
  `banca`, `grupo` y `agencia`, después de “Taquillas” y antes de
  “Configuraciones”.
- **No se agrega “Mi entidad” a la app taquilla en F3b-08.** La taquilla se
  gestiona desde el panel admin por su padre. Si el producto luego quiere que
  el operador de taquilla actualice su propio contacto, se agrega una página
  mínima (solo ficha de contacto, configuración en lectura) en un slice
  posterior.
- Tabs por query string `?tab=ficha|configuracion|participacion` para que el
  refresh y los enlaces profundos conserven la pestaña.

## 4. Identidad y fuente de datos

No se crea un endpoint nuevo. Se **extiende el payload de `GET /api/v1/user`**
con un bloque derivado `entidad`:

```json
{
  "id": 7,
  "name": "Master Test",
  "role": "master",
  "entidad": {
    "tipo": "master",
    "id": 2,
    "nombre": "Master Test",
    "codigo": "M-2"
  }
}
```

Derivación:

1. Si el usuario tiene `operador` activo, usar su `entidad` (`SuperMaster`,
   `Master`, `Banca`, `Grupo`, `Agencia` o `Taquilla`).
2. Si no, usar el vínculo del rol: `banca_id` → banca, `grupo_id` → grupo,
   `agencia_id` → agencia, `taquilla_id` → taquilla.
3. Si no hay ninguno, `entidad: null`.

- Para `super_master` y `master` el `operador.entidad` es la única fuente: no
  tienen columna `banca_id`/`grupo_id`.
- Para `banca`/`grupo`/`agencia`/`taquilla` el operador también existe, pero el
  fallback por vínculo cubre datos legacy sin operador.
- El panel usa `user.entidad`; si el payload aún no lo trae (rollout), cae al
  binding como fallback.
- Si `entidad` es `null`, la página muestra “Sin entidad asociada” y no llama
  a la API.
- La identidad se lee de `GET /api/v1/entidades/{tipo}/{id}/perfil`:
  `perfil.nombre` y `perfil.codigo` se muestran como solo lectura.
- No se edita `code`, `active` ni los vínculos (`master_id`, `banca_id`,
  `grupo_id`, `agencia_id`, `taquilla_id`).

### 4.1 Por qué la identidad es solo lectura

- `code` es la referencia estable de la entidad en reportes, tickets, cierres y
  auditoría. Cambiarlo desde una ficha de autoservicio rompería enlaces
  históricos y conciliaciones.
- `active` no es un campo de ficha: activar/desactivar una entidad dispara la
  poda/repoblación del subárbol (F2-a) y se audita como operación de árbol.
- `master_id`/`banca_id`/`grupo_id`/`agencia_id` son **movimientos de árbol**:
  cambian quién manda sobre los usuarios y disparan la revalidación de
  configuración y participación. Tienen su propia operación auditada, no un
  input en “Mi entidad”.

Ejemplo: si la banca B1 cambia su `code` de `BT001` a `BT-001`, los reportes
históricos que muestran `BT001` dejarían de coincidir. Si B1 se mueve del
master M1 al M2, sus grupos, agencias, taquillas y usuarios cambian de
ancestro; eso se hace desde la página de bancas, con advertencia y auditoría.

## 5. Pestaña Ficha

### 5.1 Campos (D-11)

Contacto:

- `email`
- `telefono`
- `direccion`
- `estado`
- `municipio`

Fiscal:

- `rif`
- `razon_social`
- `direccion_fiscal`
- `pais`
- `regimen_fiscal` (opcional)

### 5.2 Comportamiento

- Carga desde `perfil.contacto` y `perfil.fiscal`.
- Validación cliente: email, RIF, longitudes; validación servidor con el
  `ValidadorFicha` del kernel (422 con errores por campo).
- Guarda con `PUT /api/v1/entidades/{tipo}/{id}/perfil` enviando
  `{contacto, fiscal, reason_code?, reason_text?}`.
- `reason_code`/`reason_text` son **opcionales** para la ficha; si vienen, se
  persisten en el evento de auditoría.
- El nombre y el código se muestran, pero no se envían en el PUT.

### 5.3 Auditoría (fail-closed)

- Evento P1 `entity.profile_updated` (nombre tentativo), con:
  - `entity_type = {tipo}`, `entity_id = {id}`;
  - `scope` derivado de `AuditScopeResolver->forModel($entidad)`;
  - `before`/`after` con los campos cambiados, redactados por
    `AuditRedactor` (email/teléfono/RIF no se guardan en claro);
  - `reason_code`/`reason_text` si el usuario los envió.
- **Fail-closed:** la escritura de la ficha y el evento de auditoría comparten
  transacción. Si la auditoría falla, la ficha **no** se guarda y la API
  responde 500. Es una decisión explícita para esta ficha (distinta de las
  actualizaciones de entidad existentes, que son best-effort).

### 5.4 Ejemplo de evento

```text
Acción:   entity.profile_updated
Actor:    user 42 (banca)
Entidad:  banca 10
Scope:    { banca_id: 10, grupo_id: null, agencia_id: null, taquilla_id: null }
Antes:    { email: "j***@test.com", telefono: "***-***-1234" }
Después:  { email: "n***@test.com", telefono: "***-***-5678" }
Motivo:   data_correction / "Actualización de contacto"
```

El evento no guarda el email ni el teléfono en claro; `AuditRedactor` los
enmascara. No se auditan campos que no cambiaron.

## 6. Pestaña Configuración

La pestaña tiene **dos bloques distintos**:

1. **Configuración de entidad:** monedas, vigencia y tiempo de eliminación.
2. **Límites por juego:** la matriz existente de `juego_limites` (juego ×
   moneda), con la acción masiva “aplicar a todos los juegos”.

No existe un “máximo global de la entidad”. El máximo es siempre por juego; la
acción masiva solo escribe el mismo valor en cada fila, una por una.

### 6.1 Configuración de entidad (F3b-08)

| Parámetro | Control | Modo | Unidad |
|---|---|---|---|
| `monedas_permitidas` | checkboxes BS/USD | `subset` | — |
| `vigencia_premios` | input numérico | `ceiling` | días |
| `tiempo_eliminacion` | input numérico | `ceiling` | minutos |

- `max_ventas_totales` **no** se guarda a nivel de entidad. El máximo de ventas
  es `juego_limites.limite_maximo` por juego y moneda.
- La primera ola de F3b-05/05b incluyó `max_ventas_totales` como parámetro de
  entidad; este diseño lo **corrige**: queda fuera de `configuraciones_entidad`
  y el panel no lo muestra. Se retiró del catálogo kernel (A13); en base nueva
  no hay filas existentes que limpiar.
- Los parámetros `limite_minimo`, `limite_maximo` y `limite_tiempo` del catálogo
  del kernel son **por juego**; se resuelven desde `JuegoLimite`, no desde
  `ConfiguracionEntidad`.

### 6.2 Límites por juego (panel existente)

La tabla `juego_limites` guarda, por juego y moneda:

```text
juego_id, banca_id, grupo_id, taquilla_id, moneda,
limite_minimo, limite_maximo, limite_tiempo (si aplica)
```

- `porcentaje_pago` **se retira**: el modelo de tasas/comisiones se elimina.
- `participacion` legacy **se retira**: la participación vive en el módulo
  `participaciones`, no en `juego_limites`.

El panel actual `/limites` ya tiene:

- matriz juego × moneda;
- modo **entidad** (una banca/grupo/taquilla) y modo **scope** (todas las
  bancas/grupos/taquillas);
- guardado masivo por alcance (`batchLimites`);
- filtro por juego y paginación.

**F3b-08 no reconstruye ese panel.** Agrega una pestaña “Límites por juego”
dentro de “Mi entidad” que reutiliza `crearTablaLimites` en modo entidad, y
deja el panel `/limites` para el modo scope.

La tabla objetivo pasa de:

```text
Juego | Moneda | Mínimo | Máximo | % Pago
```

a:

```text
Juego | Moneda | Mínimo | Máximo | % Participación
```

- `% Participación` **no** es una columna de `juego_limites`; es una vista del
  módulo `participaciones`.
- En modo entidad, muestra la participación **de esa entidad** en cada juego
  (asignada por su padre). El hijo la ve en solo lectura.
- En modo scope, el padre puede editar la participación de cada hijo por juego.
- El guardado de `% Participación` va al endpoint de participaciones, no al de
  límites.

#### Acción “Aplicar a todos los juegos”

- Es una ayuda de UI: el usuario escribe un valor y el panel lo copia a todas
  las filas de la matriz.
- Para mínimo/máximo/tiempo, el guardado envía **una fila por juego**
  (`juego_id`, moneda, límites); el backend no crea un valor global.
- Para `% Participación`, el guardado envía **una asignación por juego** al
  módulo de participaciones; tampoco hay un porcentaje global de entidad.
- Si una celda de límite queda vacía, el juego hereda del padre; si tiene fila
  propia, esa fila manda.
- Esto permite después configurar un juego puntual sin romper el resto.

#### Herencia y techo

- Un hijo no puede superar el `limite_maximo` del padre; el mínimo no puede
  quedar por debajo del mínimo del padre.
- El panel muestra el origen (propio/heredado) y el techo del padre.
- La cascada B aplica también a límites por juego: si el padre baja un techo,
  se listan los hijos con override que quedan inválidos y se ajustan (o se
  bloquea la baja si F3b-08a no está implementado).

### 6.3 Tipos de juego definidos por el sistema

Hoy el tipo es un string (`juegos.type`) y el conocimiento de lotería está
hardcodeado en `ComisionService::topePorTipo()` y en `TOPES` del panel. Con el
retiro del modelo de comisiones, ese hardcode desaparece.

Para que el mismo panel sirva a loterías y a apuestas deportivas, el tipo debe
ser **dato del sistema**, no código:

```text
tipos_juego
  id
  codigo          (unique, ej. animalitos, tripletas, apuestas_deportivas)
  nombre
  activo
  limites_schema  (JSON: campos, etiquetas, tipos, mín/máx, obligatoriedad)
  created_by / updated_by
  timestamps
```

- `juegos.tipo_id` referencia el catálogo (migración desde `juegos.type`).
- `limites_schema` define qué columnas ve el panel y qué valida el backend.
  Ejemplo lotería:

```json
[
  {"key":"limite_minimo","label":"Mínimo","type":"decimal"},
  {"key":"limite_maximo","label":"Máximo","type":"decimal"},
  {"key":"porcentaje_participacion","label":"% Participación","type":"decimal","source":"participaciones"},
  {"key":"limite_tiempo","label":"Tiempo","type":"integer"}
]
```

  Ejemplo deportivas:

```json
[
  {"key":"limite_minimo","label":"Mínimo","type":"decimal"},
  {"key":"limite_maximo","label":"Máximo","type":"decimal"},
  {"key":"porcentaje_participacion","label":"% Participación","type":"decimal","source":"participaciones"},
  {"key":"cuota_minima","label":"Cuota mínima","type":"decimal"},
  {"key":"cuota_maxima","label":"Cuota máxima","type":"decimal"}
]
```

- `% Participación` es la misma columna para ambos sistemas; el schema permite
  agregar columnas propias de cada tipo (cuotas, etc.).
- Los campos comunes de límites siguen en columnas de `juego_limites`; los
  campos propios de un tipo van a un `valores` JSON (propuesto).
- El panel construye las columnas desde `limites_schema`; el backend valida los
  rangos de límites y delega la suma cero de `% Participación` al módulo de
  participaciones.
- Quién administra el catálogo: `super_master`/`master` desde una página
  “Tipos de juego” (nueva, F3b-05c). Cada despliegue siembra sus tipos:
  loterías en este producto, deportivas en el otro.

### 6.4 Quién edita qué

| Nivel | Config de entidad (`monedas`, `vigencia`, `tiempo`) | Límites por juego | `% Participación` |
|---|---|---|---|
| `super_master` | ✓ | ✓ | ✓ (root 100%) |
| `master` | ✓ | ✓ | ✓ (asigna a sus hijos) |
| `banca` | ✓ | ✓ | ✓ (asigna a sus hijos) |
| `grupo` | ✓ | ✓ | ✓ (asigna a sus hijos) |
| `agencia` | solo `tiempo_eliminacion` | solo lectura | solo lectura |
| `taquilla` | gestionada por su padre | sin acceso al panel | sin acceso al panel |

- `super_master` es la raíz de la configuración de entidad y de la
  participación global/por juego.
- `master` hereda del super; `banca` del master; `grupo` de la banca; `agencia`
  del grupo.
- El panel de límites conserva las reglas de edición actuales
  (`super/master/banca/grupo` escriben; `agencia` lee).
- `% Participación`: el padre asigna a sus hijos directos; el hijo la ve en
  solo lectura. Un ancestro puede ver el subárbol.

### 6.5 Ejemplos

**Ejemplo 1 — subset de monedas.** La banca tiene `bs=true`, `usd=false`. El
panel del grupo muestra USD deshabilitado con “La banca no permite USD”; si el
grupo intenta `usd=true`, el servidor responde 422.

**Ejemplo 2 — máximo por juego.** La banca define:

```text
Lotto Activo:  limite_maximo = 500
Triple Zulia:  limite_maximo = 800
```

No hay un “máximo de la banca”. Si el grupo no define nada, hereda 500 y 800
respectivamente.

**Ejemplo 3 — aplicar a todos.** La banca pulsa “Aplicar 800 a todos los
juegos”. El panel escribe 800 en la fila de cada juego; la base queda con una
fila por juego, no con un valor global. Luego puede cambiar Lotto Activo a 500
sin afectar a los demás.

**Ejemplo 4 — tipo de juego.** `animalitos` tiene columnas mín/máx/%
participación/tiempo. `apuestas_deportivas` tiene columnas mín/máx/%
participación/cuota mínima/cuota máxima. El mismo panel renderiza ambas
matrices desde `limites_schema`.

**Ejemplo 5 — participación por juego.** La banca tiene 10% asignado en Lotto
Activo; da 4% al grupo y retiene 6%. Si el grupo no define una fila propia para
Lotto Activo, hereda el 4%; si define 3%, esa fila manda y la banca retiene 7%.
El `% Participación` de la tabla es una vista de ese árbol, no un límite.

### 6.6 Render

**Config de entidad:** tarjetas con valor efectivo, origen (propio/heredado),
techo del padre, input y “volver a heredar”.

**Límites por juego:** tabla reutilizada de `crearTablaLimites`:

- columnas desde `limites_schema` del tipo de cada juego;
- `% Participación` se carga desde el módulo de participaciones;
- en modo entidad el hijo la ve en solo lectura (`participacionDe` en la
  tabla). Nota de implementación (2026-12-15): la edición por hijo/juego vive
  en la pestaña “Participación” (endpoint de participaciones); la edición
  inline de `% Participación` en modo scope queda como evolución posterior;
- indicador de origen y techo para los límites operativos;
- botón “Aplicar a todos los juegos” (copia el valor a todas las filas);
- paginación y búsqueda;
- errores 422 por celda.

### 6.7 Guardado y cascada B

- Config de entidad: `PUT /entidades/{tipo}/{id}/configuracion` con
  `{valores, reason_code, reason_text}`; motivo obligatorio.
- Límites operativos: endpoints existentes de `JuegoLimite`/`batchLimites`; una
  fila por juego y moneda.
- `% Participación`: endpoint de participaciones; una asignación por hijo y
  juego (o global); no se guarda en `juego_limites`.
- **Cascada B:** si un cambio baja un techo (config de entidad o
  `limite_maximo` por juego), se listan los descendientes con override que
  quedan inválidos, se confirma y se ajustan en la misma transacción.
- Sin F3b-08a, el panel bloquea bajar techos con descendientes afectados.

### 6.8 Auditoría (fail-closed)

- Config de entidad: evento `entity.config_updated` escrito con `critical()`
  (fail-closed: si el evento falla, no se guarda nada). El catálogo
  `AuditAction` lo clasifica P1; el controller lo persiste por la vía crítica
  igual que el perfil (`entity.profile_updated`).
- Límites operativos: el update individual es P0 fail-closed. Decisión
  (2026-12-15): el batch permanece P1 best-effort por el volumen del lote (el
  resumen antes/después se registra sin bloquear la operación).
- `% Participación`: la auditoría la emite el módulo de participaciones
  (`participacion.updated` / `participacion.reset`), P0 fail-closed.
- No se guardan hashes ni secretos; la configuración no los contiene.

## 7. Pestaña Participación

- Implementada en F3b-11: tarjetas (asignado/retenido/disponible), tabla de
  hijos directos con edición, historial (actor, motivo, porcentaje anterior),
  consulta de ganancias, aviso de entidad inactiva, modo lectura y detalle del
  422 (`maximo_permitido_bps`/`hijos_afectados`); `?tab=participacion`
  sincronizado en la URL.
- Para `taquilla` la pestaña no existe (no tiene hijos).
- El diseño funcional completo está en
  [`diseno-panel-participacion.md`](diseno-panel-participacion.md).

## 8. Contrato HTTP

Se reutilizan los endpoints de F3b-04b/05b con dos extensiones:

| Endpoint | Cambio |
|---|---|
| `GET /api/v1/entidades/{tipo}/{id}/perfil` | Sin cambios. |
| `PUT /api/v1/entidades/{tipo}/{id}/perfil` | Acepta `reason_code`/`reason_text`; emite evento P1. |
| `GET /api/v1/entidades/{tipo}/{id}/configuracion` | Sin cambios. |
| `PUT /api/v1/entidades/{tipo}/{id}/configuracion` | Exige `reason_code`; audita fail-closed (`critical()`); `null` borra el override (hereda); restricción por nivel y validación de valores; cascada B en F3b-08a. |
| `DELETE /api/v1/entidades/{tipo}/{id}/configuracion/{clave}` | Borra el override y vuelve a heredar; exige `reason_code`; audita fail-closed. |

- Autorización: `AlcanceService` (ver/editar propio o descendiente). El panel
  solo edita la entidad propia.
- Errores: 403 (fuera de alcance), 404 (tipo no soportado), 422 (validación o
  cascada), 200 con el recurso actualizado.

## 9. Estados de UI

- `loading` por pestaña.
- `403`: “No tienes acceso a esta entidad.”
- `sin entidad`: el rol no tiene binding.
- `422`: errores por campo; el resto del formulario conserva lo escrito.
- `success`: toast y recarga de la pestaña.
- `guardado sucio`: confirmación al cambiar de pestaña con cambios sin guardar
  (opcional, recomendado).

## 10. Pruebas

### Backend

- `PUT /perfil` con y sin motivo; evento P1; redacción de PII.
- `PUT /configuracion` con motivo obligatorio; evento P1; 422 por clave.
- Cascada B (si entra en F3b-08a): padre baja techo, hijos con override se
  ajustan; hijos que heredan toman el nuevo valor; transacción y auditoría.
- Autorización: cada rol edita su propia ficha; un nivel inferior no edita al
  superior; taquilla edita la suya en su app.
- `GET /user` devuelve `entidad` para super/master/banca/grupo/agencia y
  `null` cuando no hay operador ni vínculo.

### Panel

- `npm run build` (Astro).
- Checklist manual: carga de ficha, edición, error 422, configuración con
  origen/techo, intento de bajar techo con hijos, placeholder de
  participación.
- No hay harness de tests en `panel/`; si se quiere E2E, se agrega Playwright
  en un slice aparte.

## 11. Fases propuestas

| Fase | Contenido | Depende de |
|---|---|---|
| **F3b-08a** | Auditoría de ficha/config + cascada B backend | F3b-05/05b |
| **F3b-08b** | Panel admin para super/master/banca/grupo/agencia | F3b-08a |
| **F3b-08c (opcional, diferida)** | Página mínima en la app taquilla, solo si el producto quiere autoservicio de contacto | F3b-08b |
| **F3b-11** | Pestaña Participación | F3b-10 |

## 12. Decisiones para aprobar

1. **Roles:** todos los que inician sesión en el panel (super/master/banca/
   grupo/agencia) tienen “Mi entidad”; taquilla se gestiona desde la página de
   taquilla del panel admin, por su padre.
2. **Ficha:** todos los campos D-11 editables por la propia entidad; identidad
   read-only; motivo opcional; **auditoría fail-closed**.
3. **Configuración de entidad:** solo `monedas_permitidas`, `vigencia_premios`
   y `tiempo_eliminacion`; motivo obligatorio; auditoría fail-closed.
4. **Límites por juego:** se reutiliza el panel/tabla `juego_limites`
   existente; no hay valor global de entidad. “Aplicar a todos los juegos” es
   una acción masiva que escribe una fila por juego.
5. **Tipos de juego:** catálogo `tipos_juego` data-driven (`limites_schema`);
   se elimina el conocimiento hardcodeado de `animalitos/tripletas` y el
   `tope_pago` del modelo de comisiones.
6. **Participación:** `% Participación` es una vista del módulo
   `participaciones`; puede ser global o por juego. El modelo de tasas/
   comisiones se retira.
7. **Cascada B:** aprobada; se implementa en F3b-08a para configuración de
   entidad y límites por juego.
8. **Taquilla:** aprobado que no tenga “Mi entidad” propia.
9. **Pestaña Participación:** placeholder hasta F3b-11.
