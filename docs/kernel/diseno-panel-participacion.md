# Diseño — Panel “Participación” (F3b-11)

**Estado:** implementado (F3b-11) y reforzado en la remediación F3b
(2026-12-15): historial con actor/motivo/porcentaje anterior, aviso y bloqueo
de entidad inactiva, modo lectura, detalle de 422 con `maximo_permitido_bps` y
`hijos_afectados`, y consulta escalada por `asignado/10000` en raíces
no-super.
**Decisiones:** D-05 (panel), D-13 (participación).
**Depende de:** F3b-10 (kernel + API de participación).

## 1. Objetivo

Que una entidad con hijos pueda:

1. ver su porcentaje asignado, lo retenido y lo disponible;
2. asignar porcentajes a sus **hijos directos**;
3. ver el historial de cambios;
4. entender por qué un cambio no cabe (suma cero) sin romper el reparto.

La pestaña vive dentro de “Mi entidad” (F3b-08) y comparte la identidad de la
entidad. No calcula ganancias ni muestra montos de dinero: solo porcentajes.

## 2. Alcance y roles

| Rol | Panel | Participación |
|---|---|---|
| `banca` | admin | Sí (asigna a sus grupos) |
| `grupo` | admin | Sí (asigna a sus agencias) |
| `agencia` | admin | Sí (asigna a sus taquillas) |
| `taquilla` | app taquilla | No (no tiene hijos) |
| `master` / `super_master` | administración | Fuera de F3b-11; su árbol se ve en una página posterior |

- La pestaña se muestra solo si el rol tiene hijos posibles y la entidad está
  activa.
- Un usuario sin permiso de gestión ve la pestaña en modo lectura.
- El tab no aparece para taquilla.

## 3. Ubicación y navegación

- Pestaña `participacion` dentro de `/mi-entidad` (query `?tab=participacion`).
- En `AdminLayout`, el enlace “Mi entidad” ya cubre el acceso; no se agrega un
  ítem de menú separado.
- Para master/super, una página futura `/participaciones` (fuera de F3b-11)
  reutiliza el mismo componente de tabla/árbol.

## 4. Contrato de datos

La API de F3b-10 devuelve el estado del nodo:

```json
{
  "entidad": { "tipo": "banca", "id": 10 },
  "asignado_bps": 1000,
  "retenido_bps": 400,
  "disponible_bps": 600,
  "hijos": [
    {
      "tipo": "grupo",
      "id": 100,
      "nombre": "Grupo Centro",
      "codigo": "GC001",
      "porcentaje_bps": 400,
      "porcentaje": "4.00",
      "activo": true
    }
  ]
}
```

- `asignado_bps`: lo que el nodo recibió de su padre.
- `retenido_bps`: lo que el nodo conserva (incluye hijos inactivos en escrow).
- `disponible_bps`: `asignado_bps - suma(porcentajes de hijos)`.
- La suma de porcentajes de hijos nunca supera `asignado_bps`.
- El root tiene `asignado_bps = 10000`.

## 5. Interfaz

### 5.1 Encabezado

Tres tarjetas:

- **Asignado:** `asignado_bps` (ej. “10.00%”).
- **Retenido:** `retenido_bps`.
- **Disponible:** `disponible_bps`.

Si el nodo está inactivo, se muestra un aviso “Entidad inactiva: la
participación está suspendida” y se deshabilitan las acciones.

### 5.2 Tabla de hijos directos

Columnas:

| Columna | Contenido |
|---|---|
| Entidad | Nombre + código |
| Tipo | banca/grupo/agencia/taquilla |
| Porcentaje | `porcentaje` con 2 decimales |
| Estado | Activo / Inactivo |
| Acciones | Editar / Quitar asignación |

- Solo se listan hijos **directos** del árbol actual.
- Un hijo inactivo se muestra con badge y su porcentaje en escrow; no se
  permite editarlo hasta reactivarlo.
- Un hijo con 0% se muestra igual; el padre puede asignarle.

### 5.3 Modal “Asignar porcentaje”

- Input decimal (0–100, 2 decimales).
- Hint: “Disponible: X%” y “Máximo para este hijo: X%”.
- Validación cliente: no negativo, ≤ disponible + porcentaje actual del hijo.
- Motivo obligatorio (`reason_code` + `reason_text`), igual que las acciones
  auditadas.
- Al guardar: `PUT /api/v1/participaciones/{hijoTipo}/{hijoId}` con
  `{porcentaje, reason_code, reason_text}`.
- 422 del servidor:
  - `maximo_permitido_bps`: se muestra y se enfoca el input;
  - `hijos_afectados` (si bajar el porcentaje deja inválidos a los nietos): se
    lista y se bloquea el guardado hasta que el usuario ajuste primero a los
    descendientes.
- “Quitar asignación” envía `0` con motivo.

### 5.4 Historial

- Drawer o sección colapsable con las filas de
  `GET /api/v1/participaciones/{hijoTipo}/{hijoId}/historial`:
  fecha, actor, porcentaje antes/después, motivo.
- Solo lectura.
- Un ancestro puede ver el historial de su subárbol; el hijo no ve el del
  padre.

### 5.5 Consulta de ganancias

- Sub-pestaña “Consulta” dentro de Participación.
- Selector de período y de alcance: **un juego** o **total del sistema**.
- Llama a `GET /api/v1/participaciones/consulta?periodo=...&juego_id=...`.
- Muestra:

```text
Ventas           1,000,000
Premios pagados    600,000
Ganancia           400,000

Entidad        %        Monto
Banca        10.00%     40,000
Grupo         4.00%     16,000
Agencia       2.00%      8,000
Taquilla      1.00%      4,000
Retenido      ...        ...
```

- No persiste nada: si se pagan nuevos premios del período, al volver a
  consultar se actualiza la ganancia y el reparto.
- Los porcentajes se toman con la vigencia del período consultado, no con el
  árbol actual (recomendado).
- No es una simulación aparte: la consulta es la vista principal; no hay
  asientos de distribución.

## 6. Reglas de negocio visibles

- **Suma cero:** el padre no asigna más de lo que tiene.
- **Solo hijos directos:** no se salta un nivel.
- **Hijo inactivo:** suspensión con escrow; no editable hasta reactivar.
- **Movimiento:** si un hijo se mueve a otro padre y su porcentaje no cabe, el
  backend rechaza el movimiento (F3b-10); el panel muestra el máximo.
- **Bajar el porcentaje de un hijo:** si sus propios hijos quedan por encima,
  el backend rechaza; el panel lista los afectados.
- **Redondeo:** el panel solo muestra porcentajes; el redondeo de montos es del
  distribuidor, no de la UI.
- **Historial:** cada cambio es una fila nueva; no se edita el pasado.

## 7. Autorización

- El padre asigna a sus hijos directos; el hijo no se autoasigna.
- Un ancestro puede ver el subárbol y su historial; no edita la participación
  de un nieto sin pasar por el padre.
- Sin rol o fuera de alcance: 403.
- No se crea un permiso nuevo: la autorización es por árbol
  (`PoliticaAlcance`), igual que D-01/D-04.
- El modo lectura se decide por la misma autorización de gestión; el panel no
  oculta datos que el usuario ya puede ver.

## 8. Auditoría

- Cada asignación/reset emite un evento P0 (`participacion.updated` /
  `participacion.reset`) con:
  - actor, entidad hija, padre actual;
  - `antes_bps`, `despues_bps`, `motivo`;
  - sin montos de dinero.
- El historial de la API se deriva de la tabla de vigencias, no del evento de
  auditoría; ambos se conservan.

## 9. Estados de UI

- `loading`: skeleton de tarjetas y tabla.
- `403`: “No tienes acceso a la participación de esta entidad.”
- `sin hijos`: “Esta entidad no tiene hijos directos.”
- `inactiva`: aviso y acciones deshabilitadas.
- `422`: errores de suma cero o de nietos afectados, con el máximo permitido.
- `success`: toast + recarga del nodo.

## 10. Pruebas

### Backend (F3b-10)

- `GET` del nodo con asignado/retenido/disponible correctos.
- `PUT` válido, suma cero, máximo, hijo inactivo, movimiento que no cabe.
- Historial append-only y snapshot por período.
- Autorización padre/hijo/ancestro.

### Panel

- `npm run build`.
- Checklist manual: asignar, quitar, error de suma cero, nietos afectados,
  hijo inactivo, historial, modo lectura.
- Sin harness de tests en `panel/`; E2E opcional en un slice posterior.

## 11. Fases propuestas

| Fase | Contenido | Depende de |
|---|---|---|
| **F3b-11a** | Pestaña + tabla + modal de asignación | F3b-10 API |
| **F3b-11b** | Historial + modo lectura | F3b-11a |
| **F3b-11c** | Consulta de ganancias (juego/total) | F3b-11b |

## 12. Decisiones para aprobar

1. ¿La pestaña se limita a banca/grupo/agencia en el panel admin y deja
   master/super para una página posterior? **Recomendado:** sí.
2. ¿El padre solo asigna a hijos directos y el ancestro solo lee?
   **Recomendado:** sí.
3. ¿Motivo obligatorio en cada cambio? **Recomendado:** sí.
4. ¿Se rechaza bajar un porcentaje si deja inválidos a los nietos, en vez de
   cascada automática? **Recomendado:** sí.
5. ¿La consulta de ganancias entra en F3b-11? **Recomendado:** sí, en
   F3b-11c. No hay simulación ni asiento: es una consulta que se recalcula.
