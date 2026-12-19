# cierre-caja Specification

**Estado**: draft

## Purpose

Define el dominio del cierre de caja de la taquilla: desglose por método de pago, arqueo físico con faltante/sobrante por moneda, cierres manuales múltiples por día con caja compartida encadenada, cierre automático diario por taquilla activa, corrección de un cierre ya emitido autorizada por clave y motivo, reporte por rango derivado de los cierres persistidos, período abierto explícito, encadenamiento de períodos, política de tasa y autorización por jerarquía. El cierre es una operación de registro/reporte que NO bloquea la venta (D3).

## Requirements

### Requirement: Cierre diario con arqueo físico

`POST /api/v1/cierre` MUST aceptar el arqueo opcional del cajero (`arqueo_efectivo_bs`, `arqueo_efectivo_usd`, decimal nullable) y persistirlo junto al cierre. El sistema MUST calcular la diferencia por moneda `faltante_sobrante_X = arqueo_efectivo_X − total_efectivo_X`; la diferencia negativa es **faltante** y la positiva **sobrante**. El arqueo SHALL ser opcional: si se omite, la diferencia queda ausente.

#### Scenario: Cierre con arqueo conciliado

- GIVEN una taquilla con ventas y egresos en el período
- WHEN el cajero ejecuta el cierre enviando el efectivo contado (`arqueo_efectivo_bs`, `arqueo_efectivo_usd`)
- THEN el cierre persiste el contado y la diferencia por moneda
- AND la respuesta 201 incluye `total_efectivo_*`, `arqueo_efectivo_*` y `faltante_sobrante_*`

#### Scenario: Faltante

- GIVEN contado menor que el efectivo calculado
- WHEN se ejecuta el cierre
- THEN la diferencia es negativa (faltante)

#### Scenario: Sobrante

- GIVEN contado mayor que el efectivo calculado
- WHEN se ejecuta el cierre
- THEN la diferencia es positiva (sobrante)

#### Scenario: Cierre sin arqueo

- GIVEN el cajero no registra el contado
- WHEN se ejecuta el cierre
- THEN el cierre se crea sin arqueo (campos nulos) y sin diferencia

### Requirement: Desglose por método de pago

El cierre MUST desglosar `total_ventas` y `total_egresos` (y el efectivo derivado) por `metodo_pago` (`efectivo`, `transferencia`, `pago_movil`, `punto_venta`) y por moneda. El desglose MUST derivarse del `Pago.metodo_pago` capturado en origen; la suma de métodos MUST igualar el total de la moneda. El USD SHALL contabilizarse íntegro bajo `efectivo`.

#### Scenario: VES con múltiples métodos

- GIVEN pagos VES registrados con distintos `metodo_pago`
- WHEN se ejecuta el cierre
- THEN el desglose por método suma el total VES y cada método refleja su monto

#### Scenario: USD siempre efectivo

- GIVEN pagos USD
- WHEN se ejecuta el cierre
- THEN todo el USD queda bajo `efectivo`

#### Scenario: Consistencia del desglose

- GIVEN el desglose por método de una moneda
- WHEN se comparan las sumas por método con el total de esa moneda
- THEN son iguales

### Requirement: Cierres manuales múltiples por día (caja compartida encadenada)

`POST /api/v1/cierre` MUST crear SIEMPRE una fila nueva (201, `reclosed:false`), aunque ya existan cierres en el día calendario `America/Caracas` de la taquilla: las operadoras comparten la caja y cada cierre continúa el período donde terminó el anterior. El endpoint MUST NOT exigir `clave_cierre` ni `reason_code`/`reason_text`; si un cliente viejo los envía, MUST ignorarlos sin validarlos ni auditarlos. La resolución del último cierre y la inserción MUST correr en la misma transacción bloqueando la fila de la taquilla (`lockForUpdate`), de modo que dos operadores concurrentes no creen períodos solapados ni dejen huecos. La fila MUST persistir con `origen = 'manual'` y `dia_cierre` nulo. La auditoría `cierre.created` SHALL seguir siendo best-effort: la fila persiste aunque la escritura de auditoría falle.

#### Scenario: Dos cierres el mismo día crean filas distintas

- GIVEN una taquilla con un cierre registrado hoy
- WHEN se ejecuta otro cierre sin clave
- THEN se crea una fila nueva (201, `reclosed:false`)
- AND el `fecha_inicio` de la nueva iguala el `fecha_fin` de la anterior

#### Scenario: La venta posterior solo entra en el cierre siguiente

- GIVEN un cierre ya registrado y una venta posterior a su `fecha_fin`
- WHEN se ejecuta un nuevo cierre
- THEN la venta aparece solo en el cierre nuevo

#### Scenario: Cliente viejo que envía clave

- GIVEN un cliente que aún envía `clave_cierre` y `reason_code`
- WHEN ejecuta el cierre
- THEN se crea la fila igual (201) y la clave no se valida ni se audita

#### Scenario: Sin solapes ni huecos

- GIVEN tres cierres consecutivos el mismo día
- WHEN se comparan los períodos
- THEN cada inicio continúa exactamente el fin anterior

### Requirement: Cierre automático diario por taquilla activa

Un comando `cierre:automatico` MUST cerrar cada día calendario ya terminado de cada taquilla elegible con exactamente una fila automática. La elegibilidad MUST ser: `active = true`, no eliminada (SoftDeletes) y sin marca vigente de desactivación por ancestro (`desactivado_por_*`). La fila MUST cubrir `[fecha_inicio según el encadenamiento, 23:59:59 del día]`, con los cálculos normales del período (en ceros si no hubo movimientos) y sin arqueo, y MUST crearse igual si hubo cierres manuales ese día. La fila MUST llevar `created_by` nulo, `origen = 'automatico'` y `dia_cierre` = día cerrado, y una clave única `(taquilla_id, dia_cierre)` MUST garantizar una sola fila por día.

El comando MUST ser idempotente y recuperar días pendientes: sin opciones procesa desde el día siguiente al último `dia_cierre` automático hasta ayer (si nunca hubo fila automática, solo ayer), en orden ascendente y sin tocar el día en curso ni días anteriores a la creación de la taquilla; con `--day=YYYY-MM-DD` procesa solo ese día ya terminado (un día en curso o futuro, o una fecha inválida, MUST fallar con salida distinta de cero sin crear filas). Si un día pendiente ya fue sellado por un cierre posterior (p. ej. un cierre manual creado durante una caída del scheduler), el día MUST contarse como omitido sin crear fila y el motivo MUST quedar en la salida. Si un día falla (sin tasa de cambio posible o fallo de auditoría), la cadena de esa taquilla MUST detenerse en ese día —sin crear sus días posteriores—, el fallo MUST registrarse, el comando MUST seguir con las demás taquillas y la próxima corrida MUST reintentar desde el día fallido. La creación MUST ser fail-closed: fila y auditoría `cierre.created` (actor `system`, scope de la taquilla, contexto con `origen` y `dia_cierre`) van en la misma transacción. La salida MUST imprimir los conteos `creados`, `omitidos` y `fallidos`, y el código de salida MUST ser distinto de cero si hubo al menos un fallo.

#### Scenario: Taquilla activa sin movimientos

- GIVEN una taquilla activa sin movimientos en el día ya terminado
- WHEN corre el comando
- THEN se crea una fila en ceros con `dia_cierre`, `origen='automatico'`, `created_by` nulo y auditoría con actor `system`

#### Scenario: Cola del día tras un cierre manual

- GIVEN un cierre manual a las 14:00 y movimientos posteriores
- WHEN corre el comando
- THEN la fila automática cubre `[14:00, 23:59:59]` con esos movimientos

#### Scenario: Re-corrida idempotente

- GIVEN una corrida que ya creó la fila del día
- WHEN el comando corre de nuevo
- THEN no se duplica la fila

#### Scenario: Recuperación de días pendientes

- GIVEN una taquilla cuyo último `dia_cierre` automático es de hace tres días
- WHEN corre el comando
- THEN se crean las filas de los días pendientes en orden ascendente y encadenadas

#### Scenario: Día sellado por un cierre posterior

- GIVEN un día pendiente y un cierre manual posterior que ya cubrió su cola
- WHEN corre el comando
- THEN ese día se cuenta como omitido, no se crea fila y el motivo queda en la salida

#### Scenario: Fallo de un día detiene la cadena

- GIVEN tres días pendientes y sin tasa de cambio
- WHEN corre el comando
- THEN no se crea ninguna fila, la salida es distinta de cero y una corrida posterior con tasa las crea

#### Scenario: Auditoría caída

- GIVEN la escritura de auditoría caída
- WHEN corre el comando
- THEN no se crea la fila (fail-closed) y la re-corrida la crea

#### Scenario: Taquilla no elegible

- GIVEN una taquilla inactiva, eliminada o con marca de desactivación por ancestro
- WHEN corre el comando
- THEN no se crea fila para esa taquilla

#### Scenario: Taquilla creada hoy

- GIVEN una taquilla creada hoy
- WHEN corre el comando
- THEN no se crea fila de ayer (anterior a su creación)

#### Scenario: `--day` de un día pasado

- GIVEN varios días pendientes
- WHEN corre el comando con `--day` de un día ya terminado
- THEN se crea solo ese día

#### Scenario: `--day` inválido

- GIVEN `--day` con el día en curso, un día futuro o una fecha inválida
- WHEN corre el comando
- THEN la salida es distinta de cero y no se crea ninguna fila

### Requirement: Corrección de un cierre emitido (PIN + motivo)

`PUT /api/v1/cierre/{cierre}/corregir` MUST corregir la MISMA fila de un cierre ya emitido (manual o automático), sin crear otra. La autorización MUST ser `CierrePolicy::update` (404 si el cierre no existe, 403 fuera de alcance). El payload MUST exigir `clave_cierre` (`digits_between:4,8`) y `reason_code` del catálogo de auditoría existente; `reason_text` (máx. 500) y el arqueo por moneda son opcionales. La clave MUST validarse contra la cadena de la taquilla del cierre, con el mismo contador de intentos y bloqueo de 15 minutos tras 5 fallos, y la validación MUST correr fuera de la transacción de actualización para que el intento fallido persista; el intento fallido MUST auditarse fail-closed.

La corrección MUST recalcular totales, desglose y comisión del MISMO período (`fecha_inicio` y `fecha_fin` no cambian; en una fila automática el fin sigue siendo 23:59:59) y refrescar `exchange_rate_cierre` con la política de tasa actual; si no existe ninguna tasa posible MUST responder 422 sin mutar la fila. El arqueo MUST actualizarse solo si la moneda viene en el payload (`null` presente limpia arqueo y diferencia de esa moneda; ausente conserva el valor actual) y la diferencia MUST recalcularse por moneda. Un motivo inválido MUST responder 422 sin mutación. La corrección MUST guardar `reclosed_by`/`reclosed_at` y emitir `cierre.reclosed` fail-closed con before/after y motivo dentro de la misma transacción (cualquier fallo de auditoría revierte la corrección, 500), además de `clave_operativa.validated` best-effort. La clave MUST NOT persistirse ni entrar a la auditoría. `origen` y `dia_cierre` MUST NOT cambiar. La respuesta exitosa MUST ser 200 con el cierre actualizado y las relaciones de `show`. Corregir una fila MUST NOT recalcular las filas posteriores.

#### Scenario: Corrección con PIN y motivo

- GIVEN un cierre emitido y un egreso tardío dentro de su período
- WHEN se corrige con clave válida y motivo
- THEN se recalculan los totales del mismo período, las fechas quedan intactas y se guardan `reclosed_by`/`reclosed_at`

#### Scenario: Arqueo presente, nulo y ausente

- GIVEN un cierre con arqueo
- WHEN se corrige sin enviar el arqueo
- THEN el arqueo se conserva
- WHEN se corrige enviando un valor
- THEN el arqueo y la diferencia se actualizan
- WHEN se corrige enviando `null`
- THEN el arqueo y la diferencia de esa moneda se limpian

#### Scenario: Corrección de una fila automática

- GIVEN una fila automática con `dia_cierre`
- WHEN se corrige
- THEN conserva su `origen`, su `dia_cierre` y su `fecha_fin` en 23:59:59

#### Scenario: Errores de clave

- GIVEN un cierre emitido
- WHEN se corrige sin clave o con formato inválido
- THEN responde 422 de validación
- WHEN se corrige con clave incorrecta
- THEN responde 422 sin mutar la fila y el intento queda auditado
- WHEN la clave está bloqueada
- THEN responde 423 con `bloqueada_hasta`

#### Scenario: Motivo inválido o sin tasa

- GIVEN un cierre emitido
- WHEN se corrige con un `reason_code` fuera del catálogo
- THEN responde 422 sin mutación
- WHEN no existe ninguna tasa de cambio
- THEN responde 422 sin mutación

#### Scenario: Auditoría caída al corregir

- GIVEN la escritura de auditoría caída
- WHEN se corrige con clave válida
- THEN responde 500 y la fila queda sin cambios

#### Scenario: Las filas posteriores no se recalculan

- GIVEN dos cierres encadenados
- WHEN se corrige el primero
- THEN el segundo conserva sus totales

### Requirement: Preview del período con indicador del cierre de hoy (`cierre_hoy`)

`GET /api/v1/cierre/actual` MUST exponer el campo `cierre_hoy` por compatibilidad: `null` si la taquilla no tiene cierres con `fecha_fin` en el día calendario `America/Caracas`, o el último de ellos (id y fechas). El campo es INFORMATIVO: MUST NOT implicar que el próximo cierre sea un re-cierre ni que se solicite clave. La detección del día MUST usar el rango `[inicio del día, +1 día)` sobre `fecha_fin` en la zona del instante (no `whereDate`, que compara el valor crudo UTC y desplaza el día). El resto del preview SHALL permanecer igual (read-only, sin persistir).

#### Scenario: Sin cierre hoy

- GIVEN una taquilla sin cierres en el día
- WHEN se consulta `GET /api/v1/cierre/actual`
- THEN `cierre_hoy` es `null`

#### Scenario: Con cierres hoy

- GIVEN una taquilla con dos cierres manuales hoy
- WHEN se consulta `GET /api/v1/cierre/actual`
- THEN `cierre_hoy` trae el último por `fecha_fin` y la UI lo muestra como aviso informativo, sin pedir clave

#### Scenario: Solo fila automática de ayer

- GIVEN una fila automática de ayer y ningún cierre hoy
- WHEN se consulta `GET /api/v1/cierre/actual`
- THEN `cierre_hoy` es `null`

### Requirement: Período abierto explícito en la taquilla

La card "Resumen del período actual" de `cierre.astro` MUST comunicar que el período está ABIERTO y mostrar el rango visible (desde el último cierre → ahora), etiquetado como abierto, en lugar de parecer una ventana fija.

#### Scenario: Rango visible como período abierto

- GIVEN la card "Resumen del período actual"
- WHEN se renderiza
- THEN muestra el período abierto con rango visible (último cierre → ahora)

### Requirement: Reportes por rangos en la taquilla

La sección "Reporte semanal" MUST renombrarse a "Reportes por rangos" y ofrecer DOS selectores de fecha (`fecha_desde`/`fecha_hasta`) para consultar rangos arbitrarios (día/semana/custom) contra `GET /api/v1/cierre/semanal`, listar los cierres del rango con totales y desglose, y permitir imprimir el reporte. El endpoint del backend SHALL permanecer `GET /api/v1/cierre/semanal` (sin alias).

#### Scenario: Consulta de rango con dos fechas

- GIVEN la sección "Reportes por rangos"
- WHEN el cajero elige `fecha_desde` y `fecha_hasta`
- THEN consulta `GET /api/v1/cierre/semanal` con ambos parámetros

#### Scenario: Listado de cierres del rango

- GIVEN cierres persistidos dentro del rango elegido
- WHEN se carga el reporte
- THEN lista los cierres del rango con totales y desglose

#### Scenario: Impresión del reporte del rango

- GIVEN un reporte por rango cargado
- WHEN el cajero solicita imprimir
- THEN se envía el reporte del rango a la impresora

### Requirement: Reporte semanal derivado (GET /api/v1/cierre/semanal)

`GET /api/v1/cierre/semanal` MUST devolver un rollup de solo lectura de los `CierreCaja` diarios persistidos y MUST NOT persistir entidad semanal ni columna `tipo` (D1). Acepta `fecha` (ancla de la semana calendario lunes–domingo `America/Caracas`) o `fecha_desde`/`fecha_hasta`; `taquilla_id` opcional para roles administrativos. El alcance jerárquico MUST ser el mismo de `index`. La respuesta MUST incluir totales por moneda y por método, y la ventana cubierta real (rango de `fecha_fin` de los diarios incluidos). El listado `cierres[]` MUST incluir el shape completo de cada cierre (desglose por método, arqueo y faltante/sobrante) para su impresión (Q3); los totales y `ventana_cubierta` SHALL permanecer sin cambios.

#### Scenario: Rollup de semana completa

- GIVEN diarios persistidos cuyos `fecha_fin` caen en la semana
- WHEN se consulta `/api/v1/cierre/semanal?fecha=...`
- THEN devuelve totales agregados por moneda y por método y la ventana cubierta

#### Scenario: Semana sin cierres diarios

- GIVEN una semana sin diarios persistidos
- WHEN se consulta el semanal
- THEN devuelve rollup vacío (totales cero) con ventana cubierta vacía

#### Scenario: Semana incompleta

- GIVEN solo algunos días de la semana con diario
- WHEN se consulta el semanal
- THEN agrega solo los diarios existentes y expone las fechas reales incluidas (ventana cubierta)

#### Scenario: Alcance jerárquico

- GIVEN un rol `taquilla`
- WHEN consulta el semanal
- THEN solo ve su propia taquilla; un rol administrativo fuera de alcance recibe 403

#### Scenario: Cierres del rango con shape completo

- GIVEN diarios persistidos dentro del rango consultado
- WHEN se consulta `/api/v1/cierre/semanal?fecha_desde=...&fecha_hasta=...`
- THEN `cierres[]` incluye por cada cierre el desglose por método, arqueo y faltante/sobrante
- AND los totales agregados y `ventana_cubierta` permanecen iguales

### Requirement: Política de tasa de cambio (snapshot + fallback)

Cada cierre diario MUST conservar `exchange_rate_cierre` como snapshot de la tasa al momento del cierre. Si no hay tasa activa, el cierre MUST usar la última tasa por `reference_date` como fallback en lugar de fallar con 422 (OQ2). El reporte semanal SHALL NOT requerir tasa viva (usa snapshots persistidos). Si no existe ninguna tasa (activa ni histórica), el cierre MUST responder 422.

#### Scenario: Tasa activa disponible

- GIVEN una tasa activa
- WHEN se ejecuta el cierre
- THEN persiste `exchange_rate_cierre` con la tasa activa

#### Scenario: Fallback sin tasa activa

- GIVEN ninguna tasa activa pero tasas históricas por `reference_date`
- WHEN se ejecuta el cierre
- THEN usa la última tasa histórica y persiste el snapshot (no 422)

#### Scenario: Sin tasa alguna

- GIVEN ninguna tasa activa ni histórica
- WHEN se ejecuta el cierre
- THEN responde 422 con mensaje claro

### Requirement: Encadenamiento de períodos

El período de un cierre MUST ser `[fecha_inicio, fecha_fin)` con `fecha_fin = now()`. `fecha_inicio` MUST ser el `fecha_fin` del último cierre de la taquilla; si no existe, la `fecha_hora` de su primera apuesta; si no hay actividad, `now()`. El encadenamiento MUST impedir solapes entre períodos de una misma taquilla.

#### Scenario: Encadena desde el último cierre

- GIVEN un cierre previo en la taquilla
- WHEN se ejecuta un nuevo cierre
- THEN `fecha_inicio` iguala el `fecha_fin` del cierre previo

#### Scenario: Sin cierre previo

- GIVEN una taquilla sin cierres
- WHEN se ejecuta el primer cierre
- THEN `fecha_inicio` es la `fecha_hora` de su primera apuesta

#### Scenario: Sin actividad

- GIVEN una taquilla sin cierres ni apuestas
- WHEN se ejecuta el cierre
- THEN el período queda vacío (`fecha_inicio = fecha_fin = now()`)

### Requirement: Autorización por jerarquía

El cierre y su consulta MUST respetar los roles actuales. `taquilla` cierra SOLO su propia taquilla (si envía otra → 403); `super_master` cualquier taquilla; `master` solo sus bancas; `banca`/`grupo`/`agencia` dentro de su alcance y MUST enviar `taquilla_id` (422 si falta). Violaciones de alcance MUST responder 403. No se introduce un permission específico nuevo (OQ3).

#### Scenario: Taquilla cierra su caja

- GIVEN un usuario rol `taquilla` con `taquilla_id`
- WHEN ejecuta el cierre sin `taquilla_id`
- THEN crea el cierre de su propia taquilla (201)

#### Scenario: Taquilla intenta cerrar otra

- GIVEN un usuario rol `taquilla`
- WHEN envía `taquilla_id` de otra taquilla
- THEN recibe 403

#### Scenario: Admin sin taquilla_id

- GIVEN un rol administrativo
- WHEN ejecuta el cierre sin `taquilla_id`
- THEN recibe 422 (validación)

#### Scenario: Admin fuera de alcance

- GIVEN un rol administrativo con `taquilla_id` fuera de su jerarquía
- WHEN ejecuta el cierre
- THEN recibe 403

### Requirement: El cierre no bloquea la venta

El cierre MUST ser solo registro/reporte y MUST NOT bloquear la venta ni cambiar el estado operativo de la taquilla (D3). No existe candado de venta.

#### Scenario: Venta durante el cierre

- GIVEN un cierre ejecutado
- WHEN se registra una nueva apuesta después del cierre
- THEN la apuesta se registra con normalidad

### Requirement: Historial de cierres

`GET /api/v1/cierre` MUST listar cierres con alcance jerárquico, paginado (default 20), ordenado por `fecha_fin` descendente, incluyendo `taquilla.grupo.banca` y `creador`.

#### Scenario: Listado

- GIVEN cierres existentes dentro del alcance del rol
- WHEN se consulta `GET /api/v1/cierre`
- THEN devuelve la página con los cierres más recientes primero

### Requirement: Impresión del cierre y del reporte desde la taquilla

La UI `cierre.astro` MUST permitir imprimir el resultado de un cierre usando la integración de impresión existente (`electron-pos-printer`), con montos formateados (`toLocaleString('es-VE')`). La sección "Reportes por rangos" MUST permitir imprimir el reporte del rango (totales + listado con desglose) vía IPC `print-reporte` y `generateReporteHtml()`.

#### Scenario: Imprimir resultado

- GIVEN un cierre mostrado en la taquilla
- WHEN el cajero solicita imprimir
- THEN se envía a la impresora el resultado con montos formateados

#### Scenario: Imprimir reporte por rango

- GIVEN un reporte por rango mostrado en la taquilla
- WHEN el cajero solicita imprimir el reporte
- THEN se envía a la impresora el reporte con totales y el listado de cierres con desglose, con montos formateados

### Requirement: Desglose de comisión en el cuadre/cierre

El cierre/cuadre MUST exponer un desglose de comisión (bs-equivalente) calculado según la capability `comisiones`. El total MUST incluir a todos los niveles que cobran sobre las ventas de la taquilla: **banca + grupo + taquilla**, cada uno a su tasa liquidable (D11), y SHALL ser aditivo: MUST NOT alterar `ventas − egresos`, el arqueo ni la diferencia por moneda existentes.

#### Scenario: Desglose de comisión presente

- GIVEN un cierre/cuadre para un período
- WHEN se calcula
- THEN la respuesta incluye el desglose de comisión bs-equivalente

#### Scenario: El total incluye la banca

- GIVEN banca 10, grupo 20 y taquilla 100 (misma moneda) con ventas en el período
- WHEN se calcula el cierre de la taquilla
- THEN el total de comisión es la suma de los liquidables de la cadena (10 + 20 + 70 = 100)

#### Scenario: Totales existentes intactos

- GIVEN el cálculo de cierre existente
- WHEN se añade el desglose de comisión
- THEN `total_efectivo`, arqueo y faltante/sobrante no cambian

### Requirement: Reversal-pair exclusion in cierre totals

`CierreService::calcularTotales` MUST treat an annulled sale and its refund as a reversal pair: the sale is excluded from `total_ventas_*` and its refund from `total_egresos_*`, so `total_efectivo_*` is unchanged and the pair nets to zero (D6). `desglose_metodos` MUST reconcile with `total_ventas_*`: the method breakdown built from `pagos.tipo='ingreso'` MUST exclude the same annulled sales the totals exclude.

#### Scenario: pair nets in cierre

- GIVEN a period with a 1000 bs sale and its same-period refund, both annulled
- WHEN `calcularTotales` runs
- THEN `total_ventas_bs` excludes the sale and `total_egresos_bs` excludes the refund
- AND `total_efectivo_bs` is unchanged (net zero)

#### Scenario: desglose reconciles

- GIVEN an annulled sale whose `ingreso` `Pago` appears in the method breakdown
- WHEN the cierre is computed
- THEN `desglose_metodos` excludes that sale's method amount
- AND the method sums equal `total_ventas_bs`

#### Scenario: cross-window refund stays

- GIVEN a refund whose sale is outside the closing window
- WHEN `calcularTotales` runs
- THEN the refund remains an egreso (outflow)
