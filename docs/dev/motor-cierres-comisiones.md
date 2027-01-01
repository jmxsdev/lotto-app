# Motor de cierres de caja y comisiones

> **Documento histórico (F3b-10c, 2026-12-09):** el modelo de comisiones fue
> retirado y reemplazado por la participación de ganancias (D-13). La clave de
> cierre ya no es `users.clave_cierre`: vive en `claves_operativas` por entidad
> y la taquilla usa la del ancestro más cercano (R7). Se conserva como
> referencia histórica del motor anterior.

> Cómo funciona el bloque de negocio de **cierres de caja** y **comisiones**:
> modelo de dominio, flujo de un cierre, el motor de tasas, la estructura de
> datos y los reportes asociados.
>
> Los pendientes viven en [`pendientes-front.md`](pendientes-front.md).
> Para el motor de premios ver [`motor-premios.md`](motor-premios.md).

## 1. Mapa mental: un solo subsistema de comisiones

Las comisiones son **consultivas**: se calculan y se leen, no se liquidan ni se
pagan. Existe un único motor de cálculo con dos superficies de lectura.

| Superficie | Dónde vive | Cuándo se calcula | Quién lo dispara |
|---|---|---|---|
| **Snapshot del cierre** | `cierres_caja.comision_bs_equivalent` | Al cerrar caja | `CierreService` |
| **Consulta por rango** | Respuesta de `GET /comisiones/consulta` (no persiste) | Bajo demanda | `ComisionController::consulta` → `ComisionService::filasPorRango` |

El **motor de cálculo** (tasas, topes) lo comparten el snapshot, la consulta y
los reportes. La definición de tasas vive en `juego_limites.porcentaje_pago`
(con herencia taquilla → grupo → banca → default global), **no** en una tabla de
comisiones. `ComisionDefault` es solo el fallback global por moneda.

La tabla histórica `comisiones` se archivó en `comisiones_archivo_2026` y se
eliminó: hoy no es un store activo, no hay transición `pendiente → pagado` ni
flujo de pago. El archivo conserva la auditoría de las filas históricas.

## 2. Archivos que participan

### Servicios

| Archivo | Responsabilidad |
|---|---|
| `app/Services/CierreService.php` | Núcleo del cierre de caja por taquilla: período encadenado, agregados de ventas/egresos, desglose por método, arqueo/faltante-sobrante, corrección de un cierre emitido con PIN y motivo, y cierre automático diario |
| `app/Services/ComisionService.php` | Motor de tasas (cascada, topes) y cálculo consultivo por rango (`filasPorRango`). No escribe en BD |
| `app/Services/ConfiguracionService.php` | Settings globales (`configuraciones`). Hoy solo la ventana de vencimiento de apuestas; **no interviene en cierres ni comisiones** |
| `app/Services/ActivacionEfectivaService.php` | "Activo efectivo" de la jerarquía. **No lo usan cierres ni comisiones** |

### Controladores

| Archivo | Responsabilidad |
|---|---|
| `app/Http/Controllers/Api/CierreController.php` | HTTP del cierre + toda la autorización jerárquica de alcance |
| `app/Http/Controllers/Api/ComisionController.php` | Defaults globales (`defaults`, `updateDefaults`) y consulta read-only por rango (`consulta`) |
| `app/Http/Controllers/Api/ClaveCierreController.php` | Self-service de la clave de cierre (PIN 4–8 dígitos, hasheada) |
| `app/Http/Controllers/Api/PagoController.php` | Registro de **egresos** (pago de premio) únicamente; el backend recalcula el premio con el motor de premios. `ingreso`/`devolucion` se rechazan con 422 |
| `app/Http/Controllers/Api/ReporteController.php` | Fachada de reportes; delega la agregación en `ApuestaService` |

### Modelos

`CierreCaja`, `ComisionDefault`, `Pago`, `Ticket`, `Apuesta`,
`Taquilla`, `Grupo`, `Banca`, `Agencia`, `Configuracion`, `User`.

## 3. Modelo de dominio

```
super_master (global)
   └── master (super banca)  ──administra──►  Banca (bancas.master_id = users.id)
                                                   └── Grupo (grupos.banca_id)
                                                          ├── Agencia (agencias.grupo_id)   ← local físico
                                                          └── Taquilla (taquillas.grupo_id)
                                                                  └── Agencia (taquillas.agencia_id, nullable)
```

- **Banca → Grupo → Taquilla** es la cadena canónica de negocio.
- **Agencia** es un nivel *passthrough* (local físico): cuelga del grupo y las
  taquillas apuntan opcionalmente a él. **No configura límites, monedas, vigencia
  ni comisión propia.** No cobra comisión; su valor en reportes es un *rollup*
  informativo (`Σ grupo + Σ taquilla`).
- **User** se ancla a un nivel por su **rol Spatie** (`roles`/
  `model_has_roles`, única fuente de verdad) + columna foránea (`banca_id` /
  `grupo_id` / `taquilla_id` / `agencia_id`). El `master` administra bancas vía
  `bancas.master_id`.

### Roles y alcance

| Rol | Ve cierres | Puede cerrar | Consulta de comisiones |
|---|---|---|---|
| `super_master` | todo | cualquier taquilla | todo el rango |
| `master` | sus bancas (`bancas.master_id`) | taquillas de sus bancas | solo sus bancas |
| `banca` | taquillas de su banca | taquillas de su banca | no (403) |
| `grupo` | taquillas de su grupo | taquillas de su grupo | no |
| `agencia` | taquillas de su local | taquillas de su local | no |
| `taquilla` | solo la suya | su propia caja | no |

## 4. Flujo completo de un cierre de caja

### 4.1 Apertura

No hay "apertura": el cierre es un acto atómico sobre un rango que **continúa
desde el último cierre** (`resolveFechaInicio`: último `fecha_fin` → primera
`fecha_hora` de apuesta → `now()`).

Rol `taquilla` cierra su propia taquilla; roles administrativos deben enviar
`taquilla_id`, validado contra su alcance.

### 4.2 Cálculo del período (`CierreService::crearCierre`)

Cada `POST /api/v1/cierre` crea **siempre una fila nueva**: la caja es
compartida y los cierres se encadenan, así que puede haber varios en el mismo
día. No se exige clave ni motivo; si un cliente viejo los envía, se ignoran sin
validarse ni auditarse.

Dentro de `DB::transaction`:
1. `Taquilla::whereKey()->lockForUpdate()`: serializa la cadena de la taquilla
   frente a cierres concurrentes.
2. `resolverTasa()`: tasa activa; si no, la última por `reference_date`; si no hay ninguna → 422.
3. `resolveFechaInicio()`: `fecha_fin` del último cierre (mayor `fecha_fin`, y
   ante empate mayor `id`) → `fecha_hora` de la primera apuesta anterior al fin
   → el propio fin.
4. `calcularTotales()` sobre `[fechaInicio, fechaFin)` y `CierreCaja::create()`
   con `origen = 'manual'` y `dia_cierre` nulo.

La invariante de cadena (períodos sin solapes y sin huecos) es la que
garantiza el bloqueo de la fila de la taquilla.

### 4.3 Qué se calcula (`calcularTotales`)

- **Ventas** (`apuestas`): `SUM(amount_bs)`, `SUM(amount_usd)`, `SUM(total_bs_equivalent)`, excluyendo `estado='anulada'` y soft-deleted.
- **Desglose de ventas**: join a `pagos` de esas apuestas con `tipo='ingreso'`, agrupado por `metodo_pago`.
- **Egresos** (`pagos`): `tipo='egreso'` siempre, y `tipo='devolucion'` **solo
  cuando su venta no es un par de reversión** dentro del período; ambos por
  `created_at`. El mismo query filtrado alimenta `total_egresos_*` y el
  desglose de egresos, así que totales y desglose reconcilian por construcción.
  Ver §7.1.
- **Efectivo** = ventas − egresos, por moneda.
- **`desglose_metodos`**: shape `{bs|usd: {efectivo|transferencia|pago_movil|punto_venta: {ventas, egresos, efectivo}}}`. Regla AD-4: **todo el USD se normaliza a `efectivo`**.
- **`comision_bs_equivalent`**: snapshot de la comisión del período (`comisionCadena`).

### 4.4 Arqueo y faltante/sobrante

- `arqueo_efectivo_bs/usd` = lo contado (opcional).
- `faltante_sobrante_bs/usd` = `round(arqueo − total_efectivo, 2)`, o `null` sin arqueo. Negativo = faltante, positivo = sobrante.
- `exchange_rate_cierre` = tasa usada.

### 4.5 Corrección de un cierre emitido (PIN + motivo)

`PUT /api/v1/cierre/{cierre}/corregir` corrige **la misma fila** de un cierre ya
emitido (manual o automático); no crea otra. Autoriza `CierrePolicy::update`
(404 si no existe, 403 fuera de alcance).

1. La clave se valida **fuera** de la transacción de actualización
   (`validarClaveCierre` contra el ancestro más cercano con clave activa de la
   cadena de la taquilla del cierre), con el mismo contador de intentos y
   bloqueo de 15 minutos tras 5 fallos: así el intento fallido persiste aunque
   la operación se rechace, y el fallo se audita fail-closed.
2. Dentro de `DB::transaction`, con la fila bloqueada (`lockForUpdate`): se
   recalculan totales, desglose y comisión del **mismo período** (`fecha_inicio`
   y `fecha_fin` no se mueven; en una fila automática el fin sigue siendo
   23:59:59) y se refresca `exchange_rate_cierre`. Sin ninguna tasa posible →
   422 sin mutar la fila.
3. El arqueo solo se toca si la moneda viene en el payload: presente actualiza,
   `null` presente limpia arqueo y diferencia de esa moneda, ausente conserva el
   valor actual. La diferencia se recalcula por moneda.
4. Se guardan `reclosed_by` / `reclosed_at` y se emite `cierre.reclosed`
   fail-closed con before/after y motivo obligatorio en la misma transacción:
   cualquier fallo de auditoría revierte la corrección (500). Se emite además
   `clave_operativa.validated` best-effort. `origen` y `dia_cierre` no cambian.

**Corregir una fila NO recalcula las filas posteriores**: la corrección repara
solo esa fila; los períodos ya calculados que vienen después se conservan tal
como están.

La clave nunca se persiste ni entra a la auditoría.

### 4.6 Cierre automático diario

El comando `cierre:automatico` (agendado a las 00:00 con `withoutOverlapping`)
cierra cada día calendario **ya terminado** de cada taquilla elegible:
`active = true`, no eliminada (SoftDeletes) y sin marca vigente de
desactivación por ancestro (`desactivado_por_*`; la marca NO se refleja en
`active`, la escribe `MarcaDesactivacionAncestroService` sin tocar el flag
propio).

- Período: `[inicio según la cadena, 23:59:59 del día]`, con los cálculos
  normales (en ceros si no hubo movimientos después del último cierre) y sin
  arqueo. Se crea igual si hubo cierres manuales ese día.
- Fila: `created_by` nulo, `origen = 'automatico'`, `dia_cierre` = día cerrado.
  El único compuesto `(taquilla_id, dia_cierre)` garantiza una sola fila por día.
- **Idempotente con recuperación**: sin opciones procesa desde el día siguiente
  al último `dia_cierre` automático hasta ayer (si nunca hubo fila automática,
  solo ayer), en orden ascendente, sin tocar el día en curso ni días anteriores
  a la creación de la taquilla. Con `--day=YYYY-MM-DD` procesa solo ese día ya
  terminado; un día en curso o futuro, o una fecha inválida, es error con salida
  distinta de cero y ninguna fila creada.
- **Cadena protegida**: si un día pendiente ya fue sellado por un cierre
  posterior (p. ej. un cierre manual creado durante una caída del scheduler), el
  día se cuenta como omitido, no se crea fila y el motivo queda en la salida.
- **Fallo**: si un día falla (sin tasa posible o fallo de auditoría), la cadena
  de esa taquilla se detiene en ese día —no se crean sus días posteriores—, se
  registra el fallo, se sigue con las demás taquillas y la próxima corrida
  reintenta desde el día fallido. Nunca se marca un día como cerrado sin su fila.
- **Fail-closed**: fila y auditoría `cierre.created` (actor `system`, scope de
  la taquilla, contexto con `origen` y `dia_cierre`) van en la misma
  transacción; si la escritura de auditoría falla, la fila no se crea y el día
  queda pendiente.
- La salida imprime los conteos `creados`, `omitidos` y `fallidos`; el código de
  salida es distinto de cero si hubo al menos un fallo.

### 4.7 Auditoría

- `cierre.created` (P1 best-effort) en el cierre manual: la fila persiste
  aunque la escritura de auditoría falle.
- `cierre.created` **fail-closed** en la fila automática, con actor `system`.
- `cierre.reclosed` (P0 fail-closed) en la corrección, con before/after y motivo
  obligatorio; un motivo faltante o inválido responde 422 sin mutar la fila.
- Los fallos de clave se auditan fail-closed fuera de la transacción que
  revierte (`clave_operativa.validation_failed` / `clave_operativa.blocked`).
- La clave nunca entra al snapshot ni al contexto del evento.

### 4.8 Preview y semanal

- `GET /cierre/actual` → `previsualizar()`: mismos cálculos sin persistir.
  `cierre_hoy` se conserva por compatibilidad y es **informativo**: el último
  cierre con `fecha_fin` en el día calendario de la taquilla, o `null`. Ya no
  implica que el próximo cierre sea un re-cierre.
- `GET /cierre/semanal` → `reporteSemanal()`: agrega **todas** las filas
  persistidas del rango (manuales múltiples del mismo día y automáticas en
  ceros incluidas), fusiona desglose y suma arqueo, sin cambio de shape.

## 5. Motor de comisiones a fondo

### 5.1 Dónde se define

- **`comision_defaults`**: fallback global por moneda (`bs`, `usd`), `porcentaje_pago` nullable.
- **`juego_limites.porcentaje_pago`**: la definición real, por `(juego, moneda, banca|grupo|taquilla)`. La misma tabla guarda los límites min/max de venta.

> `ComisionDefault` **no** es "la comisión por defecto de una banca"; es un único default global del sistema. No hay defaults por entidad.

### 5.2 A quién aplica

- **Cobran**: banca, grupo, taquilla. **Agencia NO** (rollup informativo).
- **Cascada de tasa efectiva**: `taquilla > grupo > banca > default global`. Una fila con `porcentaje_pago = NULL` cede al siguiente nivel.

### 5.3 Fórmula exacta

Para cada `(entidad, juego, moneda)`:

```
tasaEfectiva   = primera fila no-nula en la cascada, o defaultGlobal(moneda)
sumaAncestros  = Σ tasas PROPIAS de ancestros (banca para grupo; grupo+banca para taquilla)
topeTipo       = topePorTipo(juego.type)   // animalitos 16, tripletas 25, resto 100
tasaLiquidable = min(tasaEfectiva, max(0, 100 − sumaAncestros), topeTipo)

buckets:    bs        = SUM(apuestas.amount_bs)                            // bs-only + mixtas
            usd_equiv = SUM(apuestas.amount_usd × exchange_rate_applied)   // usd-only + mixtas
comision = bs × (tasaLiquidable_bs/100) + usd_equiv × (tasaLiquidable_usd/100)
```

Un solo `round(…, 2)` al final por entidad. Solo `estado != 'anulada'`.

### 5.4 Cuándo se calcula

- **Snapshot del cierre**: en `crearCierre` / `previsualizar` (`comisionCadena`), persistido en `cierres_caja.comision_bs_equivalent`.
- **Consulta**: solo cuando un `super_master`/`master` llama `GET /comisiones/consulta`. **No hay job ni generación automática**, y la consulta **no persiste nada**: no escribe filas de comisión ni registra acciones de liquidación/pago.

### 5.5 Cómo se consulta (sin flujo de pago)

`GET /comisiones/consulta?desde=YYYY-MM-DD&hasta=YYYY-MM-DD[&banca_ids[]=…]`:
solo `super_master|master` (403 para el resto), el master limitado a sus bancas
(`banca_ids` fuera de alcance → 403). Devuelve
`{data: [{nivel, entidad_id, entidad, monto_comision}], meta: {desde, hasta, total}}`
con `monto_comision` en bs-equivalente y 2 decimales; las entidades sin ventas se
omiten. El rango es inclusivo y se normaliza a día completo
(`startOfDay`/`endOfDay`). **No existe marcar pagada, reverso, pago parcial ni
estado por fila.** El snapshot de `cierres_caja` sigue siendo la lectura del
cierre; la consulta es la lectura por entidad.

### 5.6 Reparto en la jerarquía

**No es un reparto en cascada de un monto único**, sino **una fila independiente
por nivel** con su propia `tasaLiquidable` (topada por los ancestros). Ejemplo
del test: banca propia 10 + grupo propio 20 + taquilla propia 100 ⇒ liquidables
10 / 20 / 70 (suma 100).

En reportes: grupo muestra *su* liquidable, banca *el suyo*, y **agencia** el
rollup `Σ grupo + Σ taquilla` de su subárbol.

## 6. Estructura de datos

### `cierres_caja`

`taquilla_id` (FK cascade), `fecha_inicio` / `fecha_fin` (timestamp),
`total_ventas_bs/usd`, `total_ventas_bs_equivalent`, `total_egresos_bs/usd`,
`total_efectivo_bs/usd`, `exchange_rate_cierre`, `created_by` (**nullable**: la
fila automática la crea el sistema, con la FK a `users` y su `cascade` intactos),
`arqueo_efectivo_bs/usd`, `faltante_sobrante_bs/usd`, `desglose_metodos` (json),
`comision_bs_equivalent`, `reclosed_by`, `reclosed_at`, `origen`
(`manual` | `automatico`, no nulo) y `dia_cierre` (date, nullable) con único
compuesto `(taquilla_id, dia_cierre)`.

### `comisiones_archivo_2026`

Archivo histórico de la extinta tabla `comisiones` (sin FKs ni índices únicos;
índices por columna y uno de rango). `id` preservado, `banca_id` / `grupo_id` /
`taquilla_id` (nullable, solo uno seteado), `periodo`
(`YYYY-MM-DD..YYYY-MM-DD`), `monto_comision`, `estado` (`pendiente`|`pagado`,
histórico), `fecha_inicio` / `fecha_fin`, `archivado_at`. **No es un store
activo**: ninguna ruta la escribe; se conserva para auditoría y se restaura
desde el dump si hiciera falta.

La consulta (`GET /comisiones/consulta`) no tiene tabla propia: se calcula al
vuelo desde `apuestas`, `juego_limites` y `comision_defaults`.

### `comision_defaults`

`moneda` enum(`bs`,`usd`) unique, `porcentaje_pago` nullable.

### `pagos`

`taquilla_id`, `apuesta_id` (nullable), `amount_bs/usd`,
`exchange_rate_applied`, `tipo` (`ingreso`|`egreso`|`devolucion`), `moneda`
(`bs`|`usd`|`mixto`), `metodo_pago` nullable, `concepto`, `referencia`,
`created_by`.

### `juego_limites`

`juego_id`, `banca_id`, `grupo_id`, `taquilla_id`, `moneda`,
`limite_minimo/maximo`, `porcentaje_pago`, `participacion`, `fraccion`,
`limite_tiempo`. Índice único con COALESCE por nivel.

## 7. Reportes

Todos reciben un query **pre-escalado por rol** desde `ReporteController`.

| Endpoint | Calcula |
|---|---|
| `GET /reportes/cuadre-caja` | Agrupa por nivel (`banca|grupo|agencia|taquilla`): `Venta, Pagados, Devoluciones, Vencidos, Efectivo, PesoVenta(%), Participacion(%), Comision`. `Efectivo = Venta − Pagados − Devoluciones − Vencidos` |
| `GET /reportes/ventas-totales` | `Entidad, Venta, Premio, Porcentaje, Utilidad, Participación, Total, Comision` |
| `GET /reportes/relacion-tickets` | Por ticket: `Ticket_N, Agencia, Taquilla, Usuario, Fecha, Monto, Premio, Sorteos, Jugadas, Tipo` |
| `GET /reportes/vencidos` | Tickets `estado='vencido'`, con `withTrashed` para conservar labels históricos |

### 7.1 Pares de reversión: venta anulada + devolución (D10)

La anulación de un ticket es una reversión: la venta queda `anulada` y
soft-deleted (ya no suma en ventas) y se registra una `pagos.tipo='devolucion'`
por línea. Si el reporte restara también la devolución, el mismo dinero se
descontaría dos veces (`Efectivo = −R`). Para evitarlo, toda devolución cuya
venta esté anulada/soft-deleted **y** cuya `fecha_hora` caiga dentro de la
ventana del reporte se excluye del lado de egresos.

La regla vive en un único helper, `App\Support\ReversalPairQuery::aplicar()`:

```php
ReversalPairQuery::aplicar($pagosQuery, $desde, $hasta, $halfOpen = false);
```

- `whereNotExists` sobre `apuestas as a_sale` con `from()` crudo: bypassa el
  scope global de SoftDeletes porque la venta emparejada es justamente la que
  está borrada.
- `a_sale.id = pagos.apuesta_id`.
- La venta es par si `a_sale.estado = 'anulada'` **o** `a_sale.deleted_at IS NOT NULL`.
- La ventana se evalúa sobre `a_sale.fecha_hora`, nunca sobre `pagos.created_at`:
  - `cuadreCaja` / `timeSeriesData`: `whereDate` inclusivo (`>=` / `<=`).
  - `CierreService`: half-open `[fechaInicio, fechaFin)` (`>=` / `<`).
- `pagos.apuesta_id IS NULL` no encuentra fila: `NOT EXISTS` se cumple y una
  devolución suelta sigue contando como salida real.

| Consumidor | Cambio |
|---|---|
| `ApuestaService::pagosCuadrePorNivel` | Aplica el predicado solo cuando `$tipo === 'devolucion'`; `egreso` queda intacto. `Efectivo = Venta − Pagados − Devoluciones − Vencidos` no cambia. |
| `ApuestaService::timeSeriesData` (paso 5) | Aplica el predicado a la query de `devolucion`. Las seis series (`ventas`, `premios`, `pagados`, `vencidos`, `devolucion`, `saldo`) y `saldo = ventas − (premios + pagados + devolucion)` no cambian. |
| `CierreService::calcularTotales` | Reemplaza `whereIn('tipo', ['egreso','devolucion'])` por `egreso OR (devolucion AND NOT EXISTS par-en-ventana)` con ventana half-open. |

`desglose_metodos` no cambia su query de ventas: ya corre por `Apuesta`
(scope de SoftDeletes) con `estado != 'anulada'`, por lo que la venta anulada y
su `ingreso` desaparecen juntos (AD-7). Solo se añaden aserciones de regresión:
`Σ desglose[bs].ventas === total_ventas_bs` y, para USD, todo cae en
`efectivo` (`Σ desglose[usd].ventas === total_ventas_usd`).

#### Aritmética (bs)

| Escenario | Venta | Devoluciones | Efectivo | Nota |
|---|---|---|---|---|
| Venta 1000 @10:00 + devolución 1000 @10:03, ambas en la ventana | 0 | 0 | 0 | Par de reversión: ambos lados fuera. |
| Venta anulada sin devolución | 0 | 0 | 0 | Sin regresión: la venta ya se excluía por estado. |
| Devolución de una venta **fuera** de la ventana | 0 | 1000 | −1000 | Salida real de efectivo. |
| Devolución suelta (`apuesta_id = null`) | 0 | 500 | −500 | Sigue contando. |
| Par cross-midnight dentro de una ventana multi-día | 0 | 0 | 0 (ventana) | Ver §7.2. |
| Mismo par sin D10 | 0 | 1000 | −1000 | El bug que D10 previene. |

En `CierreService` la misma aritmética aplica: un par dentro del período no
altera `total_ventas_*` ni `total_egresos_*`, así que `total_efectivo_*` queda
igual; una devolución cuya venta quedó en un cierre anterior sigue siendo
egreso del cierre nuevo.

### 7.2 Residual aceptado (design §9.7)

1. **Cross-window / cross-period.** Si la venta quedó en un cierre anterior y
   la devolución cae en el nuevo, el período pasado reporta 0 ventas (la venta
   está anulada) y el nuevo carga la devolución: el par cierra en `−R` entre
   períodos. Con `tiempo_eliminacion ≤ 120` minutos requiere un cierre dentro
   de la ventana o una venta cerca de medianoche. Un cierre ya emitido no se
   re-emite para un día pasado. La solución completa necesita `anulada_at` y
   bucketing por reversión (cambio aparte).
2. **Cross-midnight dentro de una ventana multi-día.** La ventana completa
   cierra en cero. Si cada día se consulta por separado, el día de la venta la
   excluye y el día de la devolución ya no ve la venta en su ventana: el par
   cierra en `−R` entre días. Documentado y aceptado por la misma razón que (1).
3. **Visibilidad de taquilla.** `cuadreCaja` deriva `taquillaIds` del query de
   ventas; una taquilla sin ventas en la ventana es invisible a la query de
   pagos aunque tenga devoluciones (preexistente, fuera de D10).
4. **`desglose_metodos` depende del `ingreso` de la venta.** Si falta (legacy),
   el desglose puede no cuadrar con `total_ventas_*` (hallazgo #6, fuera de D6).

## 8. Tests existentes

| Test | Garantiza |
|---|---|
| `CierreCajaTest` | Agregados por período, continuidad, fallback de tasa, arqueo, desglose (incl. USD→efectivo), jerarquía y alcance, semanal, exclusión del par de reversión y reconciliación `desglose_metodos` |
| `ComisionCierreTest` | Snapshot de comisión en el cierre (suma cero 10+20+70=100), exclusión de anuladas, preview no persiste. **Solo jerarquía de UNA taquilla** |
| `ComisionesApiTest` | Defaults (200/403/422, topes 16–17), consulta por rango (3 niveles, rango vacío, alcance `super_master`/`master`, `banca_ids` fuera de alcance → 403, roles sin acceso → 403, 422 de fechas, sin persistencia), matriz de límites. Tests del ledger eliminados |
| `ComisionServiceTest` | Motor de tasas (cascada, topes por tipo, suma cero) y `filasPorRango` (3 niveles, rango vacío, filtro `banca_ids`, base 0 omitida, redondeo 2 decimales) |
| `ComisionReporteTest` | Columna `Comision` en reportes (D11, topes, agencia rollup) |
| `ClaveCierreTest` | Hash de clave, self-service, formato PIN, candidatos válidos |
| `CuadreCajaReportTest` | Fórmula de `Efectivo`, alcance, niveles, filtros de moneda, pares de reversión (misma ventana, cross-window, devolución suelta, venta anulada sin devolución) |

## 9. Hallazgos / candidatos a issue

> Documentados aquí como referencia del riesgo. No son un tracker paralelo:
> si se aceptan, se registran en `pendientes-front.md` §7 o se abren como issue.

### Alta

1. **`CierreService::comisionCadena` sobre-cuenta con 2+ taquillas por grupo/banca.** Calcula `comisionEntidad('grupo'|'banca', …)` que suma las ventas de **todo el subárbol**, no solo la taquilla que cierra. Con una sola taquilla coincide por casualidad; con dos o más, el snapshot incluye ventas de las hermanas y `reporteSemanal` lo propaga. No hay test con 2+ taquillas.
2. ~~**`PagoController::store` marca la apuesta como `pagada` para cualquier `tipo`.** La línea de `estado='pagada'` corre también para `ingreso` y `devolucion` (y actualiza `premio_ganado`). Una devolución sobre una apuesta `vencido`/`perdida` la vuelve `pagada`, afectando `cuadre-caja`.~~ **FIXED** (`pago-devoluciones-anulacion`, WU2 + WU3 + WU4): `/pagos` es egreso-only; las devoluciones solo se registran anulando el ticket (`DELETE /tickets/{id}`); y `cuadre-caja`, `rendimiento` y `cierres` excluyen el par de reversión (§7.1) para no restar dos veces.

### Media

3. **La tasa de comisión se normaliza a día completo, desincronizada del período del cierre.** `bucketsPorEntidad` fuerza `startOfDay`/`endOfDay` mientras `calcularTotales` usa la ventana exacta `[inicio, fin)`. Con el ledger retirado esto solo afecta al snapshot y a la consulta, no a un rango persistido.

### Baja

4. **`updateDefaults` limita `porcentaje_pago` a `max:16`** aunque los topes reales por tipo son 16/25/100.
5. ~~**Verificación de rol inconsistente**: `CierreController` usa `hasRole()` (Spatie) y `ComisionController`/`ReporteController` usan la columna `$user->role`. Si divergen, la autorización diverge.~~ **FIXED** (`autorizacion-rol-unico`, WU-6): Spatie es la única fuente de rol; `CierreService::validarClaveCierre`, `ComisionController` y los seeders/backfill resuelven con `role()`/`hasRole()`, sin leer `users.role`. Ver `DivergenciaRolTest`.
6. **El desglose (desde `pagos`) puede no cuadrar con el total de ventas (desde `apuestas`)** si falta el pago ingreso. Sin aserción en runtime.
7. **`Vencidos` se cuenta dos veces por diseño** en `cuadreCaja` (dentro de `Venta` y restado en `Efectivo`); correcto pero sin comentario.
