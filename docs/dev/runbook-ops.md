# Runbook de Operaciones — lotto-app en VPS

## Estado (2026-08-19)

- **VPS**: `166.1.88.100` (host-9d346c.ns.truo.co), Debian 13, 16 GB RAM / 6 vCPU / 237 GB SSD
- **Stack**: Docker Compose en `/home/deploy/lotto-app` — `api` (FrankenPHP), `mysql` 8, `redis` 7, `scheduler` (agenda `schedule:work`), `horizon`, `caddy`
- **Acceso SSH**: SOLO por llave, usuario `deploy`. Root SSH deshabilitado.
- **API interna**: `127.0.0.1:10000` (healthcheck `GET /api/v1/juegos` → 401/200 = vivo)
- **Archivo de secretos**: `/home/deploy/lotto-app/.env.production` (permiso 600)
- **CI/CD**: GitHub Actions verde (tests+Pint → GHCR `ghcr.io/jmxsdev/lotto-app-api:latest` → deploy SSH). Slice 3 cerrado.
- **Seeder**: passwords via `SEEDER_PASSWORD` (env). Rotado en producción el 2026-08-19 (6 usuarios: super/master/banca/grupo/taquilla/demo). La copia local del password está en tu gestor y en `/tmp/opencode/secrets/seed-password.txt` (PC vieja).

## Migración del dominio a Cloudflare (requiere navegador)

1. Crear cuenta en https://dash.cloudflare.com → **Add a site** → `gzuz.dev` (plan Free)
2. Cloudflare escanea e importa los registros DNS actuales de Namecheap (revísalos)
3. Cloudflare muestra 2 nameservers (ej. `ada.ns.cloudflare.com`) → cópialos
4. En **Namecheap** → Dashboard → `gzuz.dev` → **Domain** → Nameservers → **Custom DNS** → pegar los 2 nameservers → guardar
5. Esperar propagación (minutos a ~24 h); Cloudflare mostrará "Active"
6. En Cloudflare → DNS → crear estos registros:

| Tipo | Nombre | Contenido | Proxy |
|---|---|---|---|
| A | `lotto` | `166.1.88.100` | 🟠 Proxied |
| A | `status` | `166.1.88.100` | 🟠 Proxied |
| CNAME | `panel` | `cname.vercel-dns.com` | ⚪ DNS only |

7. SSL/TLS → modo **Full (strict)**
8. Caddy emitirá los certificados automáticamente cuando `lotto.gzuz.dev` resuelva al VPS (verificar con `docker logs lotto_caddy_prod`)
9. Vercel: en el proyecto del panel → Domains → agregar `panel.gzuz.dev`

## Comandos de operación (como `deploy` en el VPS)

```bash
cd /home/deploy/lotto-app
git pull                                  # actualizar código
./deploy.sh                               # build + up + healthcheck
docker compose --env-file .env.production -f docker-compose.prod.yml ps
docker logs -f lotto_api_prod             # logs API
docker logs -f lotto_horizon_prod         # logs colas
docker logs -f lotto_scheduler_prod       # logs agenda (schedule:work)
# Rollback manual:
docker compose --env-file .env.production -f docker-compose.prod.yml up -d <imagen-anterior>
```

## Scheduler de resultados (agenda por fuente)

El servicio `scheduler` corre `php artisan schedule:work` (compose prod). Agenda:
ventana de tasa BCV `scrape_tasa_bcv_06:00` … `scrape_tasa_bcv_21:00` (16 corridas,
cada hora de 06:00 a 21:00 INCLUSIVE, EN HORA LOCAL `America/Caracas` — nunca UTC),
pasadas por fuente `scrape_{sourceKey}_{H:i}[+15|+30|+45]`, sweep
`resultados:reconciliar` cada 15 min y cierre `--day-close` a las 23:45.

```bash
docker ps | grep lotto_scheduler_prod          # Up (healthy)
docker exec lotto_scheduler_prod php artisan schedule:list   # agenda real (expresiones cron)
# Debe mostrar 16 `scrape_tasa_bcv_*` (0 6 * * * … 0 21 * * *) y NINGUNA `0 */6 * * *`
docker logs -f lotto_scheduler_prod            # ejecuciones por minuto
docker restart lotto_scheduler_prod            # tras sembrar/editar horarios (agenda congelada al arrancar)
```

La ventana de tasa se registra ANTES del guard de la tabla `juegos`: aparece en
`schedule:list` aunque la BD esté vacía o el API aún esté migrando (el scheduler
no migra). El job de tasa es idempotente: si la tasa parseada iguala la activa
(redondeada a 4 decimales) omite el INSERT y conserva la fila activa — el log del
scheduler muestra `Tasa sin cambios (X.XXXX): se omite el INSERT`.

Rollback del scheduler (vuelve al cron del host):

```bash
# 1. eliminar el contenedor (el `up -d` NO borra huérfanos)
docker rm -f lotto_scheduler_prod
# 2. re-agregar la línea cron como deploy (conservando restic):
crontab -e
# * * * * * cd /home/deploy/lotto-app && docker exec lotto_api_prod php artisan schedule:run >> /home/deploy/logs/schedule.log 2>&1
```

La transición es segura: el mutex Redis (`withoutOverlapping`) evitó el doble
dispatch durante el solapamiento, y el upsert idempotente (`saveResults`) hace
seguro re-ejecutar sin duplicados.

## Cierre automático diario de caja (`cierre:automatico`)

El servicio `scheduler` ejecuta `php artisan cierre:automatico` todos los días a
las 00:00 (`America/Caracas`, `withoutOverlapping`). El comando sella el día
calendario ya terminado de cada taquilla **efectivamente activa**: flag propio
`active` en true y cadena de ancestros (agencia → grupo → banca) activa, sin
marca de desactivación por ancestro vigente y sin eliminar (SoftDeletes).

**Qué crea**: una fila por taquilla y día cerrado, con período `[inicio según la
cadena, 23:59:59 del día]`, en ceros si no hubo movimientos, aunque ese día haya
tenido cierres manuales. La fila lleva `origen='automatico'`, `dia_cierre` = día
cerrado y `created_by` nulo (actor de sistema). La escritura es **fail-closed**:
fila y evento `cierre.created` (actor `system`) van en la misma transacción; si
la auditoría no se puede persistir, la fila no se crea y el día queda pendiente.

**Recuperación de días pendientes** (sin opciones): procesa en orden ascendente
desde el día siguiente al último `dia_cierre` automático de la taquilla hasta
ayer; si la taquilla nunca tuvo fila automática, solo ayer (sin backfill
histórico); nunca días anteriores a su creación ni el día en curso. Si un día
falla (sin tasa de cambio posible o auditoría caída), la cadena de esa taquilla
se detiene ahí —no crea sus días posteriores— y la próxima corrida reintenta
desde el día fallido. Si un cierre posterior ya selló la cola del día, el día se
cuenta como **omitido** y no se crea fila.

```bash
# Verificar la agenda: debe listar el comando a medianoche (0 0 * * *)
docker exec lotto_scheduler_prod php artisan schedule:list | grep cierre:automatico
# Corrida completa de los días pendientes (idempotente)
docker exec lotto_api_prod php artisan cierre:automatico
# Solo un día ya terminado
docker exec lotto_api_prod php artisan cierre:automatico --day=2026-08-11
```

La salida imprime el resumen `creados`, `omitidos` y `fallidos`; el código de
salida es distinto de cero si hubo al menos un fallo — es la señal para revisar
`docker logs lotto_scheduler_prod`. `--day` con el día en curso, un día futuro o
una fecha inválida aborta con error y sin crear filas.

### Migración de `origen`/`dia_cierre` y rollback

La migración `2026_12_19_000001_add_origen_and_dia_cierre_to_cierres_caja_table`
agrega `origen` (no nula, default `manual`), `dia_cierre` (date, nullable, único
compuesto `(taquilla_id, dia_cierre)`) y vuelve nullable `created_by`
conservando la FK a `users` con `SET NULL`: borrar un usuario nunca arrastra sus
cierres. El DDL de MySQL no es transaccional y `migrate` corre solo en cada
deploy: **dump de `cierres_caja` antes de migrar**.

Rollback (`php artisan migrate:rollback --step=1 --force`), verificado sobre la
base de test con filas automáticas presentes:

- **Preserva** todas las filas de `cierres_caja` —incluidas las automáticas con
  `created_by` nulo— y deja `created_by` nullable con la FK en `SET NULL`.
- **Destruye** las columnas `origen` y `dia_cierre` y el único compuesto: el
  marcador de cierre automático se pierde y no se puede reconstruir desde la base.

Camino de recuperación tras un rollback con filas automáticas: re-aplicar la
migración (`php artisan migrate --force`) deja esas filas como
`origen='manual'` con `dia_cierre` nulo y sus períodos intactos; una corrida
posterior de `cierre:automatico` cuenta esos días como `omitidos` (la cadena ya
está sellada por la fila que quedó) sin crear filas duplicadas ni solapadas. Si
se necesita recuperar el marcador `origen`/`dia_cierre`, restaurar desde el dump
previo a la migración.

## Auditoría legacy de pagos (`pagos:auditar-legacy`)

Comando **owner-gated** (WU5): detecta y corrige, solo con ids explícitos, la
corrupción histórica del flujo de pagos (C1-C5 de `design.md` §10.1). No tiene
efecto en runtime: ningún endpoint lo invoca y el default es dry-run.

### Qué detecta (C1-C5)

| Clase | Caso |
|---|---|
| C1/C2 | `apuestas.estado='pagada'` sin ninguna fila `pagos.tipo='egreso'` (premio sin evidencia de pago) |
| C3 | `tickets.estado='pagada'` con una línea `pagada` sin `egreso` |
| C4 | `tickets.estado='pagada'` sin líneas vivas |
| C5 | venta con más de un `pagos.tipo='ingreso'` |

`--apply` opera sobre ids de **apuesta** C1/C2 (incluye la línea reportada como
C3). C4 (ticket sin apuesta viva) y C5 (duplicado en `pagos`, evidencia de caja)
se reportan para revisión manual: el comando no inventa ids ni toca `pagos`.

### 1. Dry-run (siempre primero)

```bash
docker exec lotto_api_prod php artisan pagos:auditar-legacy
docker exec lotto_api_prod php artisan pagos:auditar-legacy --csv=/tmp/auditoria-pagos.csv
```

- Agrupa los hallazgos por taquilla e imprime C1/C2, C3, C4 y C5.
- **Cero escrituras de base de datos.** `--csv` solo escribe el archivo indicado.
- Exit code `0` aun cuando haya hallazgos: es un reporte, no un fallo.

### 2. Revisión y aprobación del owner

Antes de cualquier `--apply`:

1. Revisar el CSV con el owner/operador responsable de cada taquilla.
2. Confirmar que los ids a corregir son C1/C2 y que el premio esperado coincide con el ticket.
3. **Backup obligatorio** de la base antes de aplicar:
   ```bash
   docker exec lotto_mysql_prod mysqldump -u root -p"$MYSQL_ROOT_PASSWORD" lotto \
     | gzip > /home/deploy/backups/pre-auditoria-pagos-$(date +%Y%m%d-%H%M).sql.gz
   ```
4. Registrar los ids aprobados en el ticket/issue de operación.

### 3. Apply (solo ids explícitos)

```bash
docker exec lotto_api_prod php artisan pagos:auditar-legacy --apply --ids=123,456
```

- Sin `--ids` el comando **rechaza** con exit `1` y no escribe nada. Nunca hace un update en bloque.
- Por cada apuesta C1/C2: recalcula el premio con el motor (`PremiosLiquidador`, mismo camino que el egreso), pasa `pagada → ganadora` (premio > 0) o `pagada → perdida` (premio = 0) — **nunca** vuelve a `pendiente` —, restaura `detalle_apuestas.premio_ganado(_usd)` y recomputa `tickets.estado` (`anulada` / `ganador` / `pagada`).
- Conserva las filas existentes de `pagos` (evidencia de caja): no crea egresos ni modifica `pagos.amount_*`.
- **Nunca** toca `cierres_caja` ni `comisiones`.
- Escribe **un** log `auditoria.pago_legacy` por apuesta con `details.old_values` y `details.new_values` (`estado`, `premio_ganado`, `premio_ganado_usd`, `ticket_estado`).
- Un ticket multilínea cuya suma del motor no cuadra con `tickets.premio_total_*` (±0.01) se deriva a **REVISION MANUAL**: no se escribe y el comando termina con exit `1`.
- Exit `0` solo si todos los ids se aplicaron; `1` si alguno se saltó o falló.

### 4. Revert (desde el log)

```bash
docker exec lotto_api_prod php artisan pagos:auditar-legacy --revert --ids=123,456
```

- Lee el **último** log `auditoria.pago_legacy` por apuesta y restaura `old_values` (estado, premio y estado del ticket).
- Sin `--ids` rechaza con exit `1`; no escribe logs nuevos ni toca `pagos`, `cierres_caja` o `comisiones`.
- Si el estado actual ya no coincide con `new_values` (por ejemplo, un egreso posterior), el id se salta con warning: resolver manualmente.
- `--apply` y `--revert` son mutuamente excluyentes; `--dry-run` es el default.

### Rollback del slice

El comando es off por defecto y no participa del runtime. Revertir el código
(`PremiosLiquidador`, comando, delegación del controlador) no requiere compensar
datos; si ya se aplicó una corrección, usar `--revert` con los mismos ids antes
de retirar el comando.

## Archive+drop de `comisiones` (Modelo A)

La migración `2026_10_30_000001_archive_and_drop_comisiones_table` copia las
filas a `comisiones_archivo_2026` y elimina la tabla `comisiones` (el ledger de
comisiones ya no existe; la consulta es read-only). El DDL de MySQL no es
transaccional: la migración copia, verifica el conteo y solo entonces dropea; si
la copia queda corta lanza antes del `drop` y deja la tabla intacta. Aun así, el
dump es obligatorio.

**Pre-deploy (en el VPS, antes de migrar)**

```bash
docker exec lotto_mysql_prod sh -lc 'mysqldump -uroot -p"$MYSQL_ROOT_PASSWORD" lotto_db comisiones' > comisiones_$(date +%F).sql
docker exec lotto_mysql_prod mysql -uroot -p"$MYSQL_ROOT_PASSWORD" -N -e 'SELECT COUNT(*) FROM lotto_db.comisiones'   # anotar: pre
```

**Migrar**

```bash
docker exec lotto_api_prod php artisan migrate --force
```

**Post-migrate (verificación)**

```bash
# el conteo del archivo debe ser igual al pre
docker exec lotto_mysql_prod mysql -uroot -p"$MYSQL_ROOT_PASSWORD" -N -e 'SELECT COUNT(*) FROM lotto_db.comisiones_archivo_2026'
# no debe devolver filas
docker exec lotto_mysql_prod mysql -uroot -p"$MYSQL_ROOT_PASSWORD" -e "SHOW TABLES FROM lotto_db LIKE 'comisiones'"
```

Si el archivo no cuadra o `comisiones` sigue existiendo, no continuar: restaurar
desde el dump (`mysql lotto_db < comisiones_<fecha>.sql`). El `down()` de la
migración recrea `comisiones` **vacía**; las filas solo vuelven del dump.

## Taquilla Windows release (build + re-publicación)

La taquilla es una app Electron (Astro) en `taquilla/`. Las releases se publican
como instalador NSIS `Taquilla-Setup-<version>.exe` y la API las sirve vía el
feed público `GET /api/v1/releases/feed/{file}` (electron-updater, desde 1.0.3:
chequeo al boot + cada hora, descarga automática en background y aviso
obligatorio en el renderer). El build empaquetado SIEMPRE apunta a prod
(`lotto.gzuz.dev`), ignora `.env.development` y cualquier override persistido
del selector dev. `GET /api/v1/update-check` (notify-only) sigue vigente para
consumidores externos.

1. **Build local (Linux/WSL o CI)** — en `taquilla/`:
   ```bash
   pnpm electron:build:win
   ```
   Genera `taquilla/release/Taquilla-Setup-<version>.exe` (versión de
   `package.json`) y, desde 1.0.3, también el `latest.yml` del feed
   (electron-builder lo emite junto al instalador). Verificar que el bundle no
   contenga literales demo ni el selector de entorno:
   ```bash
   grep -rE "demo-device-001|00:1A:2B:3C:4D:5E|env-selector" dist/ || echo "limpio"
   ```

2. **Subir instalador y latest.yml al VPS** (como `deploy`):
   ```bash
   scp -i ~/.ssh/lotto-vps-deploy taquilla/release/Taquilla-Setup-<version>.exe deploy@166.1.88.100:/tmp/
   scp -i ~/.ssh/lotto-vps-deploy taquilla/release/latest.yml deploy@166.1.88.100:/tmp/
   ```

3. **Copiar al contenedor de la API** (en el VPS, `cd /home/deploy/lotto-app`):
   ```bash
   docker cp /tmp/Taquilla-Setup-<version>.exe lotto_api_prod:/tmp/
   docker cp /tmp/latest.yml lotto_api_prod:/tmp/
   ```

4. **Publicar la release** (mueve el .exe a `storage/app/releases`, calcula
   SHA-256, persiste el `latest.yml` en la misma transacción y reemplaza la
   fila única — sin historial):
   ```bash
   docker exec lotto_api_prod php artisan releases:publish /tmp/Taquilla-Setup-<version>.exe --release-version=<version> --latest-yml=/tmp/latest.yml
   ```
   El comando valida que el `latest.yml` declare `version:` y `sha512:` y que
   la versión coincida con la release (D6); rechaza con exit 1 si no.

5. **Verificar** — el `.exe` debe vivir en `/app/storage/app/releases`
   dentro del contenedor (ruta real del volumen, `WORKDIR=/app`; persiste
   entre deploys) y su `sha256` debe coincidir con el anunciado por
   `update-check`; además el feed debe servir 200/206:
   ```bash
   curl -sI http://127.0.0.1:10000/api/v1/releases/feed/latest.yml
   # → HTTP/1.1 200, Content-Type: application/octet-stream, sin Location
   curl -sI -H "Range: bytes=0-99" http://127.0.0.1:10000/api/v1/releases/feed/Taquilla-Setup-<version>.exe
   # → HTTP/1.1 206 Partial Content, Content-Range: bytes 0-99/<size>
   curl -s http://127.0.0.1:10000/api/v1/update-check
   # → {"version":"<version>","sha256":"...","file_size":...}
   curl -s -o /dev/null -w "%{http_code}\n" http://127.0.0.1:10000/api/v1/releases/feed/Taquilla-Setup-0.0.1.exe
   # → 404 (whitelist: solo latest.yml + artefactos de la fila vigente)
   docker exec lotto_api_prod sha256sum /app/storage/app/releases/Taquilla-Setup-<version>.exe
   # el sha256 debe coincidir con el de update-check
   ```

> **Migración tras el fix de persistencia** (volumen montado en
> `/app/storage/app/releases`): ANTES del primer deploy con el fix, extraer
> el `.exe` vigente del contenedor viejo:
> `docker exec lotto_api_prod ls -la /app/storage/app/releases/` y
> `docker cp lotto_api_prod:/app/storage/app/releases/Taquilla-Setup-<v>.exe /tmp/`.
> Si ya no existe (un deploy previo lo perdió: vivía en la capa del
> contenedor, no en el volumen), re-subirlo desde el build con el paso 2
> (`scp` desde `taquilla/release/`) y, tras el deploy, re-publicarlo con el
> paso 4 y verificar con el paso 5.

6. **Primer salto manual (solo flota < 1.0.3)**: las taquillas con 1.0.0/1.0.2
   NO tienen updater. Para llevarlas a 1.0.3 hay que instalar
   `Taquilla-Setup-1.0.3.exe` manualmente (mismo proceso de siempre:
   descargar del panel → ejecutar el instalador NSIS → aceptar el UAC).
   A partir de 1.0.3 las actualizaciones son OTA automáticas.

7. **QA gate en Windows** (el operador, no automatizable desde Linux):
   - [ ] Instalar `Taquilla-Setup-1.0.3.exe` en una PC de taquilla (1.0.2 →
     1.0.3 manual) → arrancar → splash→login→dashboard contra prod; sin
     selector de entorno; login con dispositivo registrado (headers
     `X-Device-MAC`/`X-Device-Fingerprint` reales); con la red desactivada no
     se muestra ningún error.
   - [ ] Publicar una release de prueba `1.0.4` (o re-publicar 1.0.3 con
     otro `latest.yml`) → la taquilla detecta en el próximo chequeo (boot u
     hora), descarga en background (badge de progreso) y muestra el aviso
     obligatorio con "Reiniciar e instalar ahora".
   - [ ] Interrumpir la descarga y reabrir la app → se reanuda (Range/206).
   - [ ] Con líneas de ticket o venta en curso: el botón "Postergar" es el
     único camino y exige confirmación; sin venta en curso NO se puede
     postergar (el aviso se mantiene).
   - [ ] Instalar al confirmar (quitAndInstall) y al cerrar sin confirmar
     (autoInstallOnAppQuit); nunca fuerza el cierre durante una venta.
   - [ ] Corromper `latest.yml` en el disco del VPS → `update:error` y la app
     sigue operando (las ventas no se afectan).
   - [ ] El instalador NO está firmado (SmartScreen avisa "Windows protegió su
     PC"): documentado, se acepta con "Más información → Ejecutar de todas
     formas".

### Catálogo bundled (taquilla/src/data/juegos.json)

El dashboard de la taquilla carga el catálogo desde una copia local empaquetada
(`taquilla/src/data/juegos.json`, 20 juegos) y NO desde un endpoint del backend
(REQ-CL-01). La fuente de verdad es `docs/juegos.json` (mismo repo).

Si `docs/juegos.json` cambia (nuevo juego, horarios, premios u opciones):

1. Actualizar la copia bundled con una copia literal desde el repo:
   ```bash
   git show origin/main:docs/juegos.json > taquilla/src/data/juegos.json
   ```
   (copia byte a byte; el loader valida shape, deriva familias y salvaguarda
   datos legacy Cobra→Cebra).
2. Ejecutar el harness [Lin] del loader:
   ```bash
   node taquilla/scripts/check-pure.mjs
   ```
3. Re-empaquetar la release (sección anterior): `pnpm electron:build:win` —
   la copia bundled viaja en `dist/` y DEBE quedar dentro del instalador NSIS.

Nota: la copia bundled es data (no código autorado) y conserva `version` y
`juegos` tal cual vienen de `docs/juegos.json`.

## Checklist — PC nueva

### Accesos y claves

1. Copiar la llave privada `~/.ssh/lotto-vps-deploy` (y `lotto-vps-deploy.pub`) a la PC nueva (`~/.ssh/`, permiso 600)
2. Verificar acceso: `ssh -i ~/.ssh/lotto-vps-deploy deploy@166.1.88.100`
3. (Opcional) Generar una llave nueva `ssh-keygen -t ed25519 -f ~/.ssh/lotto-vps-deploy` y agregar la `.pub` a `~/.ssh/authorized_keys` del VPS (como `deploy`)
4. Rotar la contraseña de root del VPS (proveedor o `sudo passwd root` desde el panel) y guardarla en tu gestor de contraseñas
5. Instalar y autenticar GitHub CLI: `gh auth login` (cuenta `jmxsdev`, scopes repo+workflow) — los secrets VPS_* del CI ya están en GitHub, no se copian
6. Clonar el repo: `git clone git@github.com:jmxsdev/lotto-app.git && cd lotto-app`

### Entorno local (backend)

7. Instalar PHP 8.3 + extensiones (`pdo_mysql`, `bcmath`, `zip`, `redis`, `pcntl`, `posix`), Composer, Node 20+, Docker
8. MySQL local: `sudo apt install mysql-server` o contenedor `docker run -d --name lotto-mysql -e MYSQL_ROOT_PASSWORD=root -e MYSQL_DATABASE=lotto_db -e MYSQL_USER=lotto_user -e MYSQL_PASSWORD=lotto_dev_a99d67c045151737823c1927 -p 3306:3306 mysql:8.0`
9. `cd backend && cp .env.example .env` → completar `DB_PASSWORD` y `APP_KEY` (`php artisan key:generate`)
10. `cp .env.testing.example .env.testing && composer install && npm install` (si aplica)
11. `php artisan migrate --seed` y verificar: `php artisan test` (214 passed / 2 skipped) y `vendor/bin/pint --test`

Suite en paralelo (paratest):

- Ejecutar la suite en paralelo (4 procesos): `composer test:parallel`. Los procesos se distribuyen la suite y cada worker crea su propia base `lotto_test_test_{token}` (1..4), así que el usuario MySQL necesita privilegios `CREATE`/`DROP DATABASE` y DML sobre `lotto_test_test_%`:
  ```sql
  GRANT ALL PRIVILEGES ON `lotto_test_test\_%`.* TO 'lotto_user'@'%';
  FLUSH PRIVILEGES;
  ```
  Sin ese privilegio la corrida falla con `Access denied ... CREATE DATABASE`.
- Override de procesos: `composer test:parallel -- --processes=2` (los args tras `--` van al comando `test`). Usar siempre `--processes=N`; el flag corto `-p N` NO funciona (lo filtra el runner y falla).
- Las bases `lotto_test_test_*` persisten entre corridas; se reutilizan mientras las migraciones no cambien. Solo tras cambiar migraciones/seeders usar `php artisan test --parallel --recreate-databases`.

### Verificación de producción

12. Smoke: `ssh deploy@166.1.88.100 'curl -s -o /dev/null -w "%{http_code}" -H "Accept: application/json" http://127.0.0.1:10000/api/v1/juegos'` → 401
13. Login real: ver sección de operaciones (demo@lotto.com con el password del seeder, headers `X-Device-Fingerprint`/`X-Device-MAC`)

## Roles de base de datos: aplicación sin DDL, migraciones y solo lectura

Scripts versionados (solo MySQL; la migración a PostgreSQL es una unidad aparte y
estos scripts no aplican):

- `backend/database/sql/database_user_grants.sql` — grants convergentes de las
  tres cuentas gestionadas.
- `backend/database/sql/verify_database_user_grants.sh` — tres modos:
  `--apply-grants` (aplica los grants), `--check-grant-coverage` (comprueba, solo
  lectura, que una base existente cumple la matriz) y sin argumentos (verificación
  completa contra una base desechable).

Qué puede cada cuenta, siempre acotado a la base de la app (nunca `ON *.*`,
nunca privilegios de servidor como `CREATE`/`DROP DATABASE`):

| Cuenta | Uso | Puede | No puede |
|---|---|---|---|
| aplicación | runtime de la app | SELECT/INSERT en toda la base; UPDATE/DELETE por tabla | DDL de cualquier tipo; UPDATE/DELETE sobre `audit_events` |
| migraciones | despliegues | DDL completo dentro de la base, triggers e índices | crear o eliminar bases de datos; tocar otras bases |
| solo lectura | analítica y reportes | SELECT en toda la base | cualquier escritura o DDL |

`audit_events` sigue siendo append-only en tres capas (modelo, triggers y
grants): la cuenta de aplicación solo tiene SELECT/INSERT sobre esa tabla.

### Prerrequisitos

La verificación completa aborta con salida 3 (precondición no cumplida, nunca
PASS) si falta cualquiera de estos:

- MySQL de test accesible y un cliente: `mysql` en el host, o Docker (el script
  usa `docker run --network host` con la imagen `mysql:8.4`).
- `log_bin_trust_function_creators = 1` en el servidor. El contenedor de test
  arranca en `0`; se sube como administrador
  (`SET GLOBAL log_bin_trust_function_creators = 1;`) y se restaura al cerrar.
- PHP con `pdo_mysql` y un backend con dependencias instaladas: `composer install`
  dentro de `backend/`. Si la copia de trabajo no tiene `backend/vendor` (p. ej.
  un worktree recién creado), exportá `BACKEND_DIR` apuntando a una copia del
  backend que sí las tenga; el default es `<repo>/backend`.
- `backend/.env` presente: la sonda de continuidad usa las credenciales vigentes
  de la app.
- Base y cuentas desechables que **no existan** (`DB_DATABASE`, `DB_USERNAME`,
  `DB_MIGRATIONS_USERNAME`, `DB_READONLY_USERNAME`) y cuenta de retención
  existente, o `DB_VERIFY_SEED_RETENTION_FIXTURE=1` para crearla como fixture.
- `DB_ADMIN_USERNAME` / `DB_ADMIN_PASSWORD` (la contraseña puede ir vacía en el
  MySQL de test local).

Ejemplo de invocación de la verificación completa (reemplazá los valores; las
contraseñas nunca se versionan):

```bash
DB_HOST=127.0.0.1 DB_PORT=3306 DB_DATABASE=lotto_roles_verify_local \
DB_USERNAME=lotto_app DB_PASSWORD='<app>' \
DB_MIGRATIONS_USERNAME=lotto_migrator DB_MIGRATIONS_PASSWORD='<migraciones>' \
DB_READONLY_USERNAME=lotto_readonly DB_READONLY_PASSWORD='<lectura>' \
DB_RETENTION_USERNAME=lotto_retention DB_RETENTION_PASSWORD='<retencion>' \
DB_ADMIN_USERNAME=root DB_ADMIN_PASSWORD='' \
DB_VERIFY_SEED_RETENTION_FIXTURE=1 \
backend/database/sql/verify_database_user_grants.sh
```

### Orden de trabajo en cada entorno

1. **Precondición del servidor**: `log_bin_trust_function_creators = 1` (sin ese
   valor, la migración de las guardas append-only falla con el error 1419).
2. **Bootstrap administrativo**: si la base es nueva, el administrador la crea
   (`CREATE DATABASE <db>`). La base tiene que existir antes del paso 3.
3. **Grants**: `verify_database_user_grants.sh --apply-grants`. Crea las tres
   cuentas con la matriz y exige `DB_GRANTS_CONFIRM_DATABASE=<db>`.
4. **Migrar** con la cuenta de migraciones. Si la base está vacía, dos
   migraciones eliminan tablas creadas en la misma corrida (`comisiones`,
   `comision_defaults`) y MySQL solo lo permite con `DROP` a nivel de base: el
   administrador concede ese `DROP ON <db>.*` a la cuenta de migraciones antes de
   migrar (arranque) y lo revoca el paso 5.
5. **Re-aplicar grants**: `verify_database_user_grants.sh --apply-grants`. Revoca
   el arranque del paso 4 (convergencia) y otorga los privilegios por tabla de
   las tablas nuevas. Es obligatorio después de cada migración.
6. **Verificar**:
   - sobre la base del entorno, `verify_database_user_grants.sh
     --check-grant-coverage` con `DB_GRANTS_CONFIRM_DATABASE=<db>` (solo lectura;
     sale ≠ 0 si alguna tabla o cuenta quedó fuera de la matriz);
   - la verificación completa (`verify_database_user_grants.sh` sin argumentos)
     corre contra una base **desechable que no exista**, con cuentas desechables:
     no se puede usar la base del entorno, porque el harness la crea, la migra
     desde cero y la elimina.

### Ventana de mantenimiento, snapshot y recuperación

`--apply-grants` revoca todo lo que las cuentas tengan fuera de la matriz antes
de volver a otorgarla, y **fija la contraseña de las tres cuentas** al valor de
las variables de entorno. Consecuencias:

- Ejecutalo solo dentro de una ventana de mantenimiento: entre el `REVOKE` y el
  `GRANT` las cuentas quedan sin privilegios y, si la corrida se interrumpe, la
  aplicación se queda sin UPDATE/DELETE hasta que se re-ejecute.
- Antes de aplicar, el script imprime el snapshot de `SHOW GRANTS` de las tres
  cuentas. `DB_GRANTS_SNAPSHOT_FILE=<ruta fuera del repo>` lo conserva en disco
  (permisos 600) para reconstruir los grants a mano si hace falta.
- **Recuperación**: re-ejecutá el mismo comando con las mismas variables; el
  script es convergente e idempotente y deja la matriz completa. El snapshot
  previo es el respaldo si la re-ejecución no se puede completar.
- Guardas del modo apply: `DB_GRANTS_CONFIRM_DATABASE` (debe ser igual a
  `DB_DATABASE`, aborta antes de conectarse si no coincide),
  `DB_GRANTS_ALLOW_NON_LOCAL_HOST=1` (obligatorio si `DB_HOST` no es loopback) y
  `DB_GRANTS_ROTATE_EXISTING_PASSWORDS=1` (obligatorio si alguna cuenta ya
  existe; sin ese aviso el script aborta sin cambiar ningún grant).

Consecuencias operativas:

- **Tabla nueva ⇒ re-correr grants.** Los privilegios de UPDATE/DELETE de la
  aplicación y el DROP de la cuenta de migraciones se otorgan tabla por tabla:
  una tabla creada después de la última corrida no los tiene hasta volver a
  aplicar los grants. `--check-grant-coverage` lo detecta y sale ≠ 0.
- **Base nueva (arranque).** Ver paso 4 del orden de trabajo.
- **Base de datos completa.** MySQL ata `DROP DATABASE` al privilegio `DROP` de
  esquema; por eso la cuenta de migraciones recibe `DROP` tabla por tabla y no a
  nivel de base.
- **Sin rutinas ni eventos.** Ninguna migración del repositorio crea
  procedimientos almacenados, funciones ni eventos, así que la cuenta de
  migraciones no recibe `EXECUTE`, `CREATE ROUTINE`, `ALTER ROUTINE` ni `EVENT`:
  no puede invocar ni reemplazar objetos administrativos que queden en la base.
  El procedimiento auxiliar del `.sql` corre con `SQL SECURITY INVOKER` y se
  elimina al terminar; si una invocación directa del `.sql` falla, hay que
  ejecutar `DROP PROCEDURE IF EXISTS apply_database_user_grants;` en la base
  destino.

Rotación de contraseñas: se hace re-corriendo el script de grants con las
variables vigentes y `DB_GRANTS_ROTATE_EXISTING_PASSWORDS=1`; no hay fallback
entre cuentas y la contraseña anterior de una cuenta existente es
irrecuperable (MySQL guarda solo el hash): la configuración de la app se
actualiza en la misma ventana. Variables involucradas: `DB_HOST`, `DB_DATABASE`,
`DB_USERNAME`, `DB_PASSWORD`, `DB_MIGRATIONS_USERNAME`,
`DB_MIGRATIONS_PASSWORD`, `DB_READONLY_USERNAME`, `DB_READONLY_PASSWORD`,
`DB_RETENTION_USERNAME`, `DB_RETENTION_PASSWORD` y las del administrador que
aplica (`DB_ADMIN_USERNAME`, `DB_ADMIN_PASSWORD`). Si alguna falta o está
vacía, el script aborta sin conectarse y sin cambiar ningún grant. Ninguna
contraseña se versiona: el wrapper las materializa en un temporal fuera del
repositorio.

Códigos de salida del script: `0` todo en verde (o grants aplicados), `1` falló
una sonda o no se pudieron aplicar los grants, `2` el contrato de variables o
una guarda de destino abortó antes de conectarse, `3` precondición no cumplida.

Fuera de estos scripts: la cuenta de retención de auditoría y la cuenta de
monitoreo existente no se crean, modifican ni revocan aquí. El cableado de
despliegue (compose, `entrypoint.sh`, `.env`) sigue pendiente de decisión: hoy
la app y las migraciones comparten credencial, y esta tarea no lo cambia.

**Producción no se toca en esta tarea**: la verificación corre contra una base
desechable del MySQL de test local.

## Pendientes conocidos

- **Slice 4** (2026-08-20): monitoreo (prometheus/alertmanager→Telegram/grafana/uptime-kuma en `status.gzuz.dev`), backups restic→R2, reglas de alerta, prueba real Telegram. Requiere: chat_id del bot `lotto_status_bot` y credenciales R2 de Cloudflare.
- **Migración DNS a Cloudflare** (requiere navegador; ver arriba) — desbloquea certs de Caddy y el cutover desde Render
- FrankenPHP en modo worker (requiere integración Octane/`frankenphp_handle_request`) — follow-up
- Seeder tolera duplicados con `|| echo (ok)`; revisar idempotencia de `UsersSeeder` en futuros resets de BD
- Rotar password de `super@lotto.com` (y resto de usuarios del seeder) periódicamente: cambiar `SEEDER_PASSWORD` en `.env.production` del VPS y re-ejecutar la rotación (tinker)
