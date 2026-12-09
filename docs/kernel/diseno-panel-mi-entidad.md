# Diseño — Panel “Mi entidad” (F3b-08)

**Estado:** propuesta de diseño (2026-12-08), pendiente de aprobación.
**Decisiones:** D-05 (panel), D-11 (ficha), D-04 (configuración), D-06 (auditoría).
**No implementado.**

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
| `banca` | `panel/` (admin) | Ficha, Configuración, Participación |
| `grupo` | `panel/` (admin) | Ficha, Configuración, Participación |
| `agencia` | `panel/` (admin) | Ficha, Configuración, Participación |
| `taquilla` | `taquilla/` (Electron) | Ficha, Configuración; sin Participación |
| `master` / `super_master` | fuera | Usan sus páginas de administración |

- El panel admin ya conoce `banca/grupo/agencia`; `taquilla` no está en su
  `ROLES`.
- La API es la misma para las cuatro entidades; solo cambia el contenedor.
- El primer caso implementado es **banca** (D-05), pero la página se diseña
  genérica desde el inicio.

## 3. Navegación y ruta

- Nueva página `panel/src/pages/mi-entidad.astro`.
- En `AdminLayout.astro`, agregar el enlace “Mi entidad” para
  `banca`, `grupo` y `agencia`, después de “Taquillas” y antes de
  “Configuraciones”.
- En `taquilla/`, una página equivalente (`/mi-entidad`) con el mismo
  contenido, visible desde el menú de la taquilla.
- Tabs por query string `?tab=ficha|configuracion|participacion` para que el
  refresh y los enlaces profundos conserven la pestaña.

## 4. Identidad y fuente de datos

No se crea un endpoint nuevo. El panel usa `getStoredUser()` y deriva la
entidad:

| Rol | Campo | Tipo |
|---|---|---|
| banca | `user.banca_id` | `banca` |
| grupo | `user.grupo_id` | `grupo` |
| agencia | `user.agencia_id` | `agencia` |
| taquilla | `user.taquilla_id` | `taquilla` |

- Si el rol no tiene el binding, la página muestra un estado “Sin entidad
  asociada” y no llama a la API.
- La identidad se lee de `GET /api/v1/entidades/{tipo}/{id}/perfil`:
  `perfil.nombre` y `perfil.codigo` se muestran como solo lectura.
- No se edita `code`, `active` ni los vínculos (`master_id`, `banca_id`,
  `grupo_id`, `agencia_id`, `taquilla_id`).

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

### 5.3 Auditoría

- Evento P1 `entity.profile_updated` (nombre tentativo), con:
  - `entity_type = {tipo}`, `entity_id = {id}`;
  - `scope` derivado de `AuditScopeResolver->forModel($entidad)`;
  - `before`/`after` con los campos cambiados, redactados por
    `AuditRedactor` (email/teléfono/RIF no se guardan en claro);
  - `reason_code`/`reason_text` si el usuario los envió.
- Si la escritura de auditoría falla, la ficha **sí** se guarda (P1
  best-effort), igual que las actualizaciones de entidad existentes.

## 6. Pestaña Configuración

### 6.1 Parámetros de entidad en F3b-08

Solo los parámetros que ya tienen semántica de entidad:

| Parámetro | Control | Modo | Unidad |
|---|---|---|---|
| `monedas_permitidas` | checkboxes BS/USD | `subset` | — |
| `vigencia_premios` | input numérico | `ceiling` | días |
| `tiempo_eliminacion` | input numérico | `ceiling` | minutos |
| `max_ventas_totales` | input numérico | `ceiling` | Bs (global por entidad) |

- `limite_minimo`, `limite_maximo` y `limite_tiempo` son **por juego**; no se
  exponen en F3b-08. Necesitan la tabla/UI por juego (slice posterior,
  propuesto F3b-05c/F3b-12).
- `max_ventas_totales` en el panel es el global de la entidad; el override por
  juego queda para el slice de límites por juego.

### 6.2 Render

Cada parámetro se muestra como una tarjeta:

- valor efectivo (`efectiva[clave].valor`);
- origen: `propio`, `heredado` (con el nivel del padre) o `global`;
- techo/piso del padre (`limite_padre`);
- input editable;
- acción “Volver a heredar” cuando hay override propio (envía el valor
  efectivo del padre o elimina el override; se define en implementación).

### 6.3 Guardado y cascada B

- Se envían solo las claves modificadas:
  `PUT /api/v1/entidades/{tipo}/{id}/configuracion` con
  `{valores, reason_code, reason_text}`.
- `reason_code` es **obligatorio** para configuración (afecta límites de
  dinero).
- Validación servidor: 422 por clave; el panel muestra el error en la tarjeta.
- **Cascada B:** si la entidad tiene descendientes con overrides y el cambio
  baja un techo, D-04 exige advertencia + lista de afectados + auditoría.
  El backend de F3b-05/05b aún no implementa la cascada. El diseño la separa:
  - **F3b-08a (backend):** preview de afectados y aplicación transaccional de
    la cascada B, con auditoría.
  - **F3b-08b (panel):** modal de confirmación con la lista de afectados.
  Si F3b-08a se difiere, el panel **bloquea** bajar un techo cuando hay
  descendientes con override y muestra “Requiere cascada (F3b-08a)”; no se
  permite un guardado que dejaría hijos inválidos.

### 6.4 Auditoría

- Evento P1 `entity.config_updated`, con `entity_type`, `entity_id`, `scope`,
  `before`/`after` de las claves cambiadas y el motivo.
- No se guardan hashes ni secretos; la configuración no los contiene.

## 7. Pestaña Participación

- En F3b-08 se muestra un placeholder: “Disponible cuando cierre D-13
  (F3b-11)”.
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
| `PUT /api/v1/entidades/{tipo}/{id}/configuracion` | Exige `reason_code`; emite evento P1; cascada B en F3b-08a. |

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
- Autorización: banca edita su ficha; grupo/agencia no editan a la banca;
  taquilla edita la suya.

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
| **F3b-08b** | Panel admin banca/grupo/agencia | F3b-08a |
| **F3b-08c** | Página “Mi entidad” en la app taquilla | F3b-08b (misma API) |
| **F3b-11** | Pestaña Participación | F3b-10 |

## 12. Decisiones para aprobar

1. **Roles:** banca/grupo/agencia en el panel admin; taquilla en su app;
   master/super fuera.
2. **Ficha:** todos los campos D-11 editables por la propia entidad; identidad
   read-only; motivo opcional.
3. **Configuración:** solo parámetros de entidad en F3b-08; límites por juego
   en un slice posterior; motivo obligatorio.
4. **Cascada B:** se implementa en F3b-08a; sin ella el panel no permite bajar
   techos con descendientes afectados.
5. **Auditoría:** eventos P1 con PII redactada; ficha best-effort,
   configuración con motivo obligatorio.
6. **Participación:** placeholder hasta F3b-11.
