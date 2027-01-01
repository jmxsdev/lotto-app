# comisiones Specification (retirada)

**Estado**: retirada en F3b-10c (sincronizada en la remediación F3b, 2026-12-15)

## Purpose

El modelo de tasas/comisiones fue **retirado** y reemplazado por la participación de ganancias (D-13). Ya no existen `ComisionService`, `ComisionDefault`, las rutas `/api/v1/comisiones`, la columna `juego_limites.porcentaje_pago` ni los permisos `view_comisiones`/`manage_comisiones` (retirados del seeder).

## Requirements

### Requirement: Sin superficie de comisiones

El sistema MUST NOT exponer endpoints, servicios, columnas configurables ni permisos de comisiones. `juego_limites` conserva solo `limite_minimo`, `limite_maximo` y `limite_tiempo`; el reparto de ganancias vive en `participaciones` (`diseno-participaciones.md`). El snapshot histórico `cierres_caja.comision_bs_equivalent` permanece en 0 para cierres nuevos.

#### Scenario: Rutas retiradas

- GIVEN una petición a `/api/v1/comisiones` o `/api/v1/comisiones/defaults`
- WHEN se envía
- THEN responde 404/405 (la ruta no existe)

#### Scenario: Permisos retirados

- GIVEN el catálogo de permisos sincronizado
- WHEN se buscan `view_comisiones`/`manage_comisiones`
- THEN no existen (el seeder los elimina)

#### Scenario: Límites sin porcentaje_pago

- GIVEN un ítem de límite con `porcentaje_pago` o `participacion`
- WHEN se valida/persiste
- THEN el campo no se acepta ni se serializa (ver spec `limites`)
