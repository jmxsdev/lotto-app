# Changelog

Todas las versiones notables de la Taquilla se documentan en este archivo.

El formato sigue [Keep a Changelog](https://keepachangelog.com/es/1.1.0/) y el
versionado es [SemVer](https://semver.org/lang/es/).

## [2.2.0] — 2026-12-02

Release de Taquilla que convierte la tripleta de animalitos en jugada de día
(sin selector de horarios), muestra los sorteos que acertaron en ganadores y
comprobantes, deshabilita la tripleta al pasar el corte, centraliza la
selección de animalitos y envía el juego por slug (identidad estable entre la
taquilla y el backend).

### Agregado

- **Tripleta de día**: en modo Tripleta el dashboard oculta el selector de
  horarios y muestra el rango válido «desde el siguiente sorteo hasta el último
  del día»; el ticket de venta y la reimpresión del historial imprimen ese
  rango. La venta exige al menos 3 sorteos futuros (misma regla que el backend).
- **Sorteos acertados**: `GET /tickets/ganadores` expone las horas de los 3
  sorteos que liquidaron la tripleta (`resultado_ids`); la vista de ganadores y
  el comprobante de pago las muestran. `GET /tickets` y `GET /tickets/{id}`
  adjuntan `sorteos` por apuesta para el comprobante.
- **Corte visible de Tripleta**: el botón Tripleta se deshabilita con
  `aria-disabled` y una leyenda cuando quedan menos de 3 sorteos futuros; el
  estado se refresca cada 15 s aunque el cajero esté en la columna de selección.
- **Identidad por slug**: la venta envía `juego_slug` además de `juego_id`; el
  backend resuelve el juego por slug y cae al id legacy. Evita vender otro juego
  cuando los ids del catálogo embebido no coinciden con una BD sembrada desde
  cero.

### Cambiado

- **`selectedAnimal` único**: `seleccionarOpcion()` centraliza la construcción
  de la selección; `numero` es `number | null` (nunca `NaN`) y los comodines
  Selva conservan su `value` canónico. Acepta strings numéricos del DOM.
- **Horarios**: `filtrarHorariosFuturos` y `sorteosFuturos` se apoyan en
  `sorteosValidos` (una sola implementación del filtro).
- **Backend**: `/tickets` y `/apuestas` aceptan `juego_slug`; cada línea exige
  slug o id. `ApuestaStoreRequest` toma las reglas del plugin del juego resuelto
  por slug y exige que cada línea de `/tickets` sea un objeto.

### Corregido

- **`NaN` en la selección de animalitos**: el click de animal ya no produce
  `numero: NaN` (se normaliza a `null`) y la búsqueda por dígito/input numérico
  conserva el `value` de los comodines.
- **Slug inexistente**: la venta devuelve 422 y revierte el ticket completo
  (atomicidad); un `juego_id` legacy inexistente también devuelve 422 sin
  persistir.
- **Reimpresión**: las horas de los sorteos se normalizan a `H:i` con Carbon y
  se ordenan cronológicamente, admitiendo datos históricos sin cero a la
  izquierda.
- **Robustez**: una línea malformada devuelve 422 (antes podía terminar en 500);
  el listado de tickets ya no hace una consulta por apuesta multi-sorteo; el
  mensaje de slug inexistente se limita a 60 caracteres.

### Técnico

- `taquilla/package.json` sube a `2.2.0`.
- Tests integrados: `check-pure` 722/722 (rango de sorteos, estado UI del corte,
  identidad de venta, normalización de número), impresión 106/106 (2 casos
  nuevos a 32 columnas), `TripletaMultiSorteoTest` (ganadores, `index` y `show`)
  y `TicketJuegoSlugTest` (slug sobre id, atomicidad, legacy, `/apuestas`, falta
  de identidad y línea malformada). La suite PHPUnit requiere MySQL `lotto_test`.
- Compatibilidad: taquilla nueva ↔ backend viejo (el campo extra se ignora) y
  taquilla vieja ↔ backend nuevo (fallback por `juego_id`). En una BD fresca se
  requiere desplegar backend y taquilla juntos.

## [2.1.2] — 2026-12-01

### Corregido

- **Impresión raw en Windows**: el transporte usa `StartDocPrinter` con datatype
  `RAW` + `WritePrinter` (Win32) en lugar de `PrintQueue.AddJob()`, que dependía
  del datatype por defecto del driver y descartaba los bytes ESC/POS en colas
  EMF/XPS. Mismos mensajes, códigos de error y contrato IPC.

## [2.1.1] — 2026-11-19

Release de Taquilla que hace configurable la impresora térmica desde la app y
elimina los fallos de impresión silenciosos.

### Agregado

- **Configuración de impresora en la app**: botón en el encabezado y modal con
  selección de impresora y papel (58/80 mm), nueva detección, prueba de
  impresión y guardado en `userData/printer-config.json`.
- **Detección automática**: una sola impresora térmica se configura sola en
  58 mm; con cero o varias se abre el modal; las impresoras de oficina se marcan
  como no compatibles y no se guardan automáticamente.
- **Errores de impresión visibles**: venta, reimpresión, historial, ganadores,
  cierre y reporte muestran el fallo y ofrecen «Configurar impresora» cuando
  falta configuración. El ticket creado y el snapshot de reimpresión se
  conservan aunque la impresión falle.
- **Reanudación de sesión**: al abrir la app con un token vigente, el login
  valida `GET /user` y entra al dashboard sin pedir credenciales; un token
  inválido vuelve al formulario y una caída de red no cierra la sesión.

### Cambiado

- **La configuración de impresora ya no usa variables de entorno**:
  `printer-config.json` es la única fuente; los valores ausentes o inválidos
  vuelven a 58 mm / 32 columnas / 384 puntos.

### Técnico

- Canales IPC `print:list-printers`, `print:get-config`, `print:set-config` y
  `print:test`; guardado atómico (`temp + rename`) y validación del nombre
  contra las impresoras enumeradas.
- `pnpm test:printing` 103/103 y E2E 14/14; se agregan los casos de arranque sin
  impresora, fallo de impresión en la venta y reanudación de sesión.

## [2.1.0] — 2026-11-17

### Cambiado

- **Impresión térmica nativa ESC/POS**: tickets, comprobantes de pago, cierres y
  reportes por rango se imprimen directamente en la impresora (58 mm / 32
  columnas por defecto) sin pasar por el diálogo del sistema. Se retiró la ruta
  HTML de respaldo y los generadores HTML.

### Técnico

- **Migración de impresión a TypeScript**: el módulo `taquilla/electron/main/printing/`
  pasa de `.cjs` a fuentes `.ts` (`core/`, `infra/`, `documents/`, `types.ts`) y se
  compila con esbuild a CommonJS en `printing/dist/` mediante `pnpm build:printing`.
  Sin cambios de comportamiento, defaults, mensajes ni contrato IPC. `test:printing`,
  `electron:dev`, `electron:build`, `electron:build:win` y `e2e` construyen primero.

## [2.0.1] — 2026-11-09

Release de Taquilla que alinea anulación de tickets y re-cierre de caja con la
auditoría obligatoria de motivos (#89).

### Agregado

- **Motivo en anulación de ticket**: input obligatorio bajo el serial, tanto en
  el modal F10 del dashboard como en la acción “Anular” del historial; el
  `DELETE /tickets/{id}` envía `motivo` y el backend lo registra en auditoría.
- **Motivo en re-cierre de caja**: select obligatorio antes de re-cerrar; se
  envía como `reason_code` y queda en `cierre.reclosed`.

### Corregido

- Layout del modal de anulación: label e input apilados, input a ancho completo
  y sin desborde lateral en el modal de 440 px.

### Técnico

- `taquilla/package.json` sube a `2.0.1`; el backend desplegado exige
  `motivo`/`reason_code` en esos dos flujos.
- Los E2E de anulación y cierre cubren el motivo obligatorio.

## [2.0.0] — 2026-11-05

Release de Taquilla que cierra el retiro del juego Terminal Activo. La jugada
terminal sigue vendible como modalidad del Trío Activo; lo que desaparece es el
tipo de juego `terminales`.

### Cambiado

- **Catálogo de 20 juegos**: el catálogo bundled deja de incluir
  `terminal-activo` y se mantiene byte-idéntico a `docs/juegos.json`.
- **Contrato de tipo**: `TipoJuego` y `TIPOS_VALIDOS` aceptan solo
  `animalitos|tripletas`; cargar un catálogo con `tipo: 'terminales'` falla con
  `"tipo" inválido`. `TipoLineaTicket` también deja de declarar `terminales`.
- **Sin secciones Terminales**: la taquilla y el panel solo ofrecen pestañas de
  resultados Animalitos y Tripletas, y el dashboard ya no tiene ramas de venta
  para el tipo retirado.

### Técnico

- Ruptura del contrato de tipo en el front: la taquilla `1.2.0` sigue operando
  contra el backend nuevo sin cambios de ids; el número de versión sube a
  `2.0.0` para señalar que un catálogo con `terminales` ya no carga.
- Los tickets históricos con payload `{numero}` se siguen imprimiendo como
  `#05` por el formateo de tripletas.
- `check-pure` verifica el rechazo de `tipo: 'terminales'` al cargar catálogo.

## [1.2.0] — 2026-11-05

Release de Taquilla que retira la sección Terminales. La jugada terminal no
desaparece: se sigue vendiendo como modalidad del Trío Activo.

### Cambiado

- **Sección Terminales retirada**: la taquilla ya no ofrece la pestaña
  Terminales en el dashboard ni en la página de resultados, y el panel deja de
  mostrarla en Resultados Loterías. La jugada terminal se vende como modalidad
  del Trío Activo (2 últimas cifras del triple elegido, 60×).

### Técnico

- El catálogo se mantiene en 21 juegos byte-idéntico a `docs/juegos.json` y el
  backend sigue aceptando el tipo `terminales`: las taquillas sin actualizar
  continúan vendiendo terminal sin errores. El retiro del juego
  `terminal-activo` llega en un release posterior.

## [1.1.0] — 2026-10-30

Release de Taquilla con tipo de pago, posicionales por triple y la primera
versión de la tripleta de animalitos multi-sorteo.

### Agregado

- **Tipo de pago en la venta**: selector obligatorio antes de imprimir, con
  cuatro métodos para Bs (transferencia, efectivo, punto de venta, pago móvil)
  y «USD efectivo» para tickets en dólares. El método viaja en el POST, se
  guarda en el snapshot y se imprime en el ticket.
- **Posicionales por triple**: las modalidades posicionales (`terminal`,
  `punta`, `uña`) exigen elegir el triple vendido (A/B/C) y el ticket lo
  muestra para auditoría.
- **Tripleta de animalitos multi-sorteo**: Cazalotón (200×) y Loto Chaima
  (50×) ofrecen el modo Tripleta con selección de 3 animales distintos; el
  backend liquida contra 3 sorteos del mismo día. Primera versión del flujo
  (issue #63).
- **Resaltado USD**: el resumen y los juegos se resaltan en verde cuando la
  venta es en dólares.

### Cambiado

- **Retiro del terminal Táchira**: el catálogo deja de ofrecer el terminal y
  explicita sus modalidades vigentes.
- **Reimpresión y anulación**: reimprimir con `+` y anular por serial desde el
  historial.

### Corregido

- **Ticket de tripleta de animalitos**: el ticket, el historial y el
  comprobante muestran `Tripleta (A, B, C)` en lugar de una jugada vacía.
- **E2E**: el screenshot inicial con ancho 0 ya no hace fallar el harness.

### Técnico

- Harness E2E Playwright + Electron para login, venta single/multi, premio,
  anulación, grilla, cierre, tipo de pago y smoke.
- `check-pure` cubre el texto de la tripleta de animalitos en ticket y recibo.

## [Unreleased]

Comisiones pasan a **modelo consultivo** (Modelo A): se calculan y se consultan,
sin ledger de liquidación. La venta y el pago de premios de la taquilla no
cambian.

### Agregado

- **Consulta de comisiones por rango**: `GET /api/v1/comisiones/consulta`
  (`desde`, `hasta`, `banca_ids[]`) devuelve una fila por entidad con
  `monto_comision` en bs-equivalente (2 decimales). Solo lectura: no persiste ni
  expone estado.

### Cambiado

- **Comisiones consultivas**: la página `/comisiones` del panel pasa a consulta
  read-only por rango; se eliminan las acciones de liquidar y pagar. El snapshot
  de cierre (`comision_bs_equivalent`), los reportes y los defaults globales se
  mantienen.
- **Retiro del ledger `comisiones`**: se eliminan el modelo, las relaciones, las
  rutas y los tests de liquidación/pago. Las filas históricas se archivan en
  `comisiones_archivo_2026` (sin FKs) antes de eliminar la tabla.

### Técnico

- Migración `2026_10_30_000001_archive_and_drop_comisiones_table`: copia →
  verifica conteo → drop; `down()` recrea `comisiones` vacía y no restaura filas.
- Runbook: dump de `comisiones` y gate de conteo antes de `migrate --force`;
  verificación post-migración del archivo y de la ausencia de la tabla.

## [1.0.3] — 2026-10-02

Primera versión con actualización automática (OTA). Las taquillas con una
versión anterior a 1.0.3 (sin updater) requieren una instalación manual de
esta versión; a partir de ella las siguientes se actualizan solas.

### Agregado

- **Auto-update OTA** (TQ-10): la taquilla empaquetada chequea el feed de
  releases al iniciar y cada hora, descarga la nueva versión en background y
  muestra un aviso obligatorio con "Reiniciar e instalar ahora".
- **Feed público electron-updater**: `GET /api/v1/releases/feed/{file}` sirve
  `latest.yml`, el instalador `.exe` y su `.blockmap` (descarga parcial
  Range/206, sin autenticación, sin compresión).
- **Guard de venta**: la instalación nunca se fuerza durante una venta o
  ticket en curso; solo se puede postergar con confirmación explícita y el
  aviso reaparece al terminar la condición (o al reiniciar).

## [1.0.2] — 2026-10-01

Correcciones del historial, del copy de pago y de las modalidades.

### Corregido

- **Anulación**: los tickets anulados quedan visibles en el historial con badge
  `ANULADA` y sin acciones (antes desaparecían por el scope de soft-delete).
- **Confirmación de pago**: muestra el premio pagado (Bs y/o $) en vez del
  total apostado del ticket.

### Cambiado

- **Modalidades de tripletas**: selector en grilla de dos columnas, con
  navegación por fila (↑/↓) y por columna (←/→).

## [1.0.1] — 2026-10-01

Hotfix de la Taquilla.

### Corregido

- **Dashboard**: el icono referenciado antes de su inicialización (TDZ) rompía
  el renderizado del panel.
- **Comprobante de pago**: se imprime al registrar el pago y admite
  reimpresión; los totales se derivan de los pagos registrados.
- **Tiempo de anulación**: configurable por el panel (1..8760 horas).
- **Navegación de tripletas**: se recorre con las flechas del teclado.
- **Foco directo a Número**: el cursor entra directo al input de Número.

## [1.0.0] — 2026-09-28

Primera versión estable. Ciclo completo del producto: la taquilla vende con
modalidades reales, paga premios contra resultados oficiales y el panel
gestiona juegos, vencimientos y ganadores del día.

### Agregado

- **Pago de premios** (TQ-01): pago de tickets `ganadora` vía `POST /pagos`
  (egreso) con resultado real de la API — sin "éxito" falso, montos derivados
  del premio declarado, soporte de moneda (Bs / $ / mixto) y cascada de
  apuestas `pendiente` → `pagada`.
- **Catálogo bundled** (TQ-06): el dashboard carga el catálogo desde una copia
  local empaquetada (`taquilla/src/data/juegos.json`, 21 juegos) y expone los
  premios normalizados por juego; La Ricachona queda oculta (`vendible=false`).
- **Estados de ticket** (TQ-02/TQ-03): chips `ganador`/`vencido`, filtros en el
  historial, badge por apuesta y ticket "resuelto sin ganadores" — el estado
  nunca se inventa, cae al estado real de la API.
- **Resultados** (TQ-04): renderizado de `figuras[]` (trofeo + animal +
  número), `comodín`, `patronus`, `arrimao` y `pegadito`, con iconos Lucide
  únicamente.
- **Modalidades single-draw** (TQ-05a): punta, terminal, uña, aproximación,
  signo terminal, signo solo, arrimao y pegadito, con validación de dígitos y
  `premio_posible > 0` en la venta.
- **Multi-selección same-draw** (TQ-05b): cruzado, Par A+B (Chance) y tripleta
  (Cazalotón/Chaima) vía `selecciones[]`, con validación backend dedicada.
- **Panel** (PN-01/02/04/05): toggle de juegos, página de configuración del
  vencimiento de apuestas (1..8760 horas, roles `super_master|master`, 403 para
  banca), rótulo "Ganadores Hoy" con el total real de ganadoras del día y
  topbar dinámico por página.

### Cambiado

- Backend: `Tripletas::validarApuesta` y `Animalitos::validarApuesta`
  aceptan las modalidades nuevas y `selecciones[]`, reutilizando `modalidadDe`
  (201 por modalidad, 422 con dígitos/animales inválidos).
- Taquilla: selector de modalidades y grafo de zonas del teclado ampliado para
  multi-selección.

### Corregido

- El botón Pagar usaba `estado === 'pendiente'`; ahora usa `esPagableTicket`
  (tickets en `ganador` con apuestas `ganadora` sin pagar también pagables).
- Se eliminó el `catch` vacío del toggle de juegos en el panel: el error real
  se muestra vía modal y el estado persiste tras recargar.

### Técnico

- Instalador NSIS `Taquilla-Setup-1.0.0.exe` (`artifactName` derivado de
  `package.json`, fuente única de versión).
- Publicación de release vía `releases:publish --release-version=1.0.0`;
  `GET /api/v1/update-check` responde `version=1.0.0` (notify-only, la taquilla
  nunca auto-instala).

[1.0.0]: https://github.com/jmxsdev/lotto-app/releases/tag/v1.0.0