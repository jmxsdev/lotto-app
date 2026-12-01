### ESTRUCTURA DEL MONOREPO (Raíz del proyecto)

```
lotto-app/                           # Raíz del proyecto
├── docker-compose.yml               # Orquestación de servicios (MySQL, Redis, Nginx)
├── .env.example                     # Variables de entorno de ejemplo para todo el stack
├── README.md                        # Documentación general del proyecto
├── deploy.sh                        # Script de despliegue (opcional)
│
├── backend/                         # 🟦 BACKEND + DASHBOARD ADMIN (Laravel)
│   ├── app/
│   │   ├── Console/
│   │   │   ├── Commands/            # Comandos Artisan personalizados
│   │   │   └── Kernel.php           # Programación de tareas (cron)
│   │   ├── Exceptions/              # Manejador de excepciones
│   │   ├── Http/
│   │   │   ├── Controllers/         # Controladores API y Web
│   │   │   │   ├── Api/             # Endpoints para la taquilla (v1/)
│   │   │   │   │   ├── AuthController.php
│   │   │   │   │   ├── ApuestaController.php
│   │   │   │   │   ├── PagoController.php
│   │   │   │   │   ├── CierreController.php
│   │   │   │   │   └── ActivacionController.php
│   │   │   ├── Middleware/          # Middlewares (VerifyMac, etc.)
│   │   │   ├── Requests/            # Form Requests (validaciones)
│   │   │   └── Resources/           # Transformación de datos (API Resources)
│   │   ├── Jobs/                    # Trabajos encolados (Scrapers, Cierres, Vencimientos)
│   │   │   ├── ScrapeSourceJob.php
│   │   │   ├── ScrapeResultsJob.php
│   │   │   ├── ScrapeExchangeRateJob.php
│   │   │   ├── ExpireUnclaimedPrizesJob.php
│   │   │   └── MarcarApuestasVencidasJob.php
│   │   ├── Listeners/               # Eventos y Listeners (para logs de auditoría)
│   │   ├── Mail/                    # Mails de notificación
│   │   ├── Models/                  # Modelos Eloquent
│   │   │   ├── User.php
│   │   │   ├── Banca.php
│   │   │   ├── Grupo.php
│   │   │   ├── Taquilla.php
│   │   │   ├── Apuesta.php
│   │   │   ├── Pago.php
│   │   │   ├── CierreCaja.php
│   │   │   ├── ExchangeRate.php
│   │   │   ├── Juego.php
│   │   │   ├── PluginJuego.php
│   │   │   └── Log.php
│   │   ├── Policies/                # Políticas de autorización (ej. ApuestaPolicy)
│   │   ├── Plugins/                 # 🧩 SISTEMA DE PLUGINS (CORAZÓN MODULAR)
│   │   │   ├── Contracts/           # Interfaces obligatorias
│   │   │   │   └── JuegoInterface.php
│   │   │   ├── Juegos/              # Cada juego es una clase PHP aquí
│   │   │   │   ├── Animalitos.php   # Plugin ejemplo (implementa la interfaz)
│   │   │   │   └── ... (nuevos juegos se agregan aquí sin tocar el core)
│   │   │   └── Scrapers/            # Lógica de scraping específica por juego
│   │   │       ├── BaseScraper.php
│   │   │       └── AnimalitosScraper.php
│   │   ├── Providers/               # Service Providers
│   │   │   ├── AppServiceProvider.php
│   │   │   ├── AuthServiceProvider.php (registra Policies)
│   │   │   └── PluginServiceProvider.php (escanea y registra los plugins)
│   │   └── Services/                # Lógica de negocio pesada
│   │       ├── CierreService.php    # Cálculo de cierre de caja (dual moneda)
│   │       ├── ExchangeRateService.php # Gestión de tasa activa
│   │       └── ComisionService.php  # Cálculo de comisiones
│   ├── bootstrap/                   # Carga inicial de Laravel
│   ├── config/                      # Archivos de configuración
│   │   ├── app.php
│   │   ├── sanctum.php              # Configuración de tokens API
│   │   ├── horizon.php              # Configuración de colas (Redis)
│   │   ├── permission.php           # Configuración de Spatie Roles
│   │   └── exchange.php             # Configuración personalizada (moneda base, etc.)
│   ├── database/
│   │   ├── factories/               # Fábricas para testing
│   │   ├── migrations/              # 📦 TODAS las migraciones del sistema
│   │   │   ├── 2024_..._create_bancas_table.php
│   │   │   ├── 2024_..._create_taquillas_table.php
│   │   │   ├── 2024_..._create_exchange_rates_table.php
│   │   │   └── ...
│   │   └── seeders/                 # Datos de prueba (roles, juegos, etc.)
│   ├── lang/                        # Traducciones (opcional)
│   ├── public/                      # Punto de entrada público (index.php, assets)
│   ├── resources/
│   │   ├── css/                     # CSS global (Vite; sin vistas Blade)
│   │   ├── js/                      # JS global (Vite; sin vistas Blade)
│   │   └── views/                   # Sin vistas Blade tras #81
│   ├── routes/
│   │   ├── api.php                  # 📡 RUTAS PARA LA T AQUILLA (versión /api/v1)
│   │   ├── console.php              # Rutas para comandos Artisan
│   │   └── channels.php             # Broadcasting (si aplica)
│   ├── storage/                     # Logs, cache, archivos temporales
│   ├── tests/                       # Pruebas (Unit, Feature, Mocking)
│   │   ├── Unit/
│   │   └── Feature/
│   ├── .env                         # Variables de entorno (no committear)
│   ├── artisan                      # Ejecutable de Laravel
│   ├── composer.json                # Dependencias PHP (Laravel, Spatie, Guzzle, etc.)
│   └── phpunit.xml                  # Configuración de pruebas
│
├── taquilla/                        # 🖥️ FRONTEND DE TAQUILLA (Electron + Astro)
│   ├── package.json                 # Dependencias (Astro, Electron, keytar, etc.)
│   ├── pnpm-lock.yaml / yarn.lock   # Bloqueo de dependencias
│   ├── .env                         # Variables de entorno (URL_API, etc.)
│   ├── .gitignore                   # Ignorar dist/, node_modules/, build/
│   │
│   ├── astro.config.mjs             # Configuración de Astro (build estático)
│   ├── tsconfig.json                # Configuración de TypeScript (Astro + Electron)
│   ├── vite.config.ts               # Configuración Vite (usado por Astro)
│   │
│   ├── src/                         # 📂 CÓDIGO FUENTE DE ASTRO (UI)
│   │   ├── components/              # Componentes reutilizables (Astro/Vue/React)
│   │   │   ├── layout/
│   │   │   │   └── BaseLayout.astro
│   │   │   ├── ui/
│   │   │   │   ├── BotonMoneda.astro # Inputs para BS/USD
│   │   │   │   ├── TicketCard.astro
│   │   │   │   └── CalculadoraPago.astro
│   │   │   └── ...
│   │   ├── layouts/                 # Layouts principales
│   │   │   └── DefaultLayout.astro
│   │   ├── pages/                   # 🚀 RUTAS DE LA APLICACIÓN (Vistas)
│   │   │   ├── index.astro          # Redirige a activacion o login
│   │   │   ├── activacion.astro     # Pantalla de activación por código
│   │   │   ├── login.astro          # Pantalla de login de operador
│   │   │   ├── dashboard.astro      # Menú principal de la taquilla
│   │   │   ├── apuestas/
│   │   │   │   ├── nueva.astro      # Formulario para apostar (pago mixto)
│   │   │   │   └── historial.astro  # Listado de apuestas del turno
│   │   │   ├── resultados.astro     # Consulta de resultados del sorteo
│   │   │   └── cierre.astro         # Resumen y cierre de caja
│   │   ├── styles/                  # CSS/SCSS globales
│   │   │   └── global.css
│   │   ├── utils/                   # Utilidades del frontend
│   │   │   ├── api.ts               # Cliente Axios/Fetch para consumir Laravel
│   │   │   ├── currency.ts          # Funciones de formateo BS/USD
│   │   │   └── validators.ts
│   │   └── store/                   # Estado global (Zustand/Pinia/Signals)
│   │       └── authStore.ts
│   │
│   ├── public/                      # Archivos estáticos (favicon, logos)
│   │   └── logo.png
│   │
│   ├── electron/                    # ⚡ CÓDIGO DE ELECTRON (NATIVO)
│   │   ├── main/
│   │   │   ├── main.cjs             # Proceso principal (ventana, protocolos, arranque)
│   │   │   ├── ipcHandlers.cjs      # IPC: MAC, versión, impresión, updater
│   │   │   ├── printing/            # Impresión nativa ESC/POS: .ts (core/, infra/, documents/) + dist/ CJS
│   │   │   ├── upstream.cjs         # Resolución del upstream de la API
│   │   │   └── updater.cjs          # Auto-actualización OTA
│   │   ├── preload/
│   │   │   └── preload.cjs          # Script de precarga (expone APIs seguras al DOM)
│   │   └── build/                   # Scripts para empaquetado (electron-builder)
│   │       ├── builder.json         # Configuración del .exe (icono, nombre)
│   │       └── afterPack.js         # Hooks post-empaquetado
│   │
│   ├── dist/                        # 📦 ASTRO BUILD (generado automáticamente)
│   │   # (Contiene HTML, CSS, JS estático; NO se sube al repo)
│   │
│   └── build/                       # 📦 ELECTRON BUILD (el .exe final)
│       # (Contiene el instalador de Windows; NO se sube al repo)
│
└── docs/                            # 📄 DOCUMENTACIÓN ADICIONAL
    ├── api/                         # Colección de Postman/Insomnia
    ├── manual-usuario/              # Manual de uso para operadores
    └── arquitectura/                # Diagramas ER y de flujo
```

---

### DETALLE DE CARPETAS CLAVE Y SU PROPÓSITO

| Ruta | ¿Qué va aquí? | ¿Quién lo usa? |
|------|---------------|----------------|
| **`backend/app/Plugins/Juegos/`** | Cada nuevo juego de lotería (ej. `Animalitos.php`, `Raspaditos.php`). Debes implementar la `JuegoInterface`. **Aquí se agregan los plugins sin modificar el núcleo.** | Backend (Laravel) |
| **`backend/app/Plugins/Scrapers/`** | La lógica específica para raspar los resultados oficiales de cada juego. | Jobs de Laravel |
| **`backend/routes/api.php`** | Endpoints que consumirá la app de taquilla (ej. `/api/v1/apuestas`, `/api/v1/activar`). | Frontend (Electron) |
| **`taquilla/src/pages/`** | Cada archivo `.astro` aquí se convierte en una pantalla (ruta) de la taquilla. | Operador de taquilla |
| **`taquilla/electron/main/`** | Código que corre en el proceso principal de Electron. Aquí se lee la **MAC Address**, se maneja la impresión térmica y se carga la UI (que viene del build de Astro). | Sistema operativo (Windows) |
| **`taquilla/electron/preload/`** | Puente seguro entre el proceso principal (Node) y el DOM de Astro. Expone funciones como `window.electron.getMac()` para que el frontend pueda pedir la MAC. | Frontend (Astro) |

---

### ARCHIVOS DE CONFIGURACIÓN ESENCIALES

- **`docker-compose.yml`** (Raíz): Define los contenedores de **MySQL 8**, **Redis**, y **Nginx** (para servir Laravel). Todos los servicios se levantan con un solo comando.
- **`backend/.env`**: Configuración de base de datos, Redis, URL del scraper, tasa de cambio por defecto, y `APP_URL` (para que la taquilla sepa dónde apuntar).
- **`backend/config/exchange.php`**: Archivo personalizado que guardará configuraciones como `'default_currency' => 'VES'` o `'dollar_rate_update_interval' => 60` (minutos).
- **`taquilla/.env`**: Variable `VITE_API_URL=http://backend.local/api/v1` (Astro usa `import.meta.env`). La configuración de la impresora vive en `userData/printer-config.json`; ver «Impresión nativa ESC/POS».
- **`taquilla/electron/build/builder.json`**: Configuración de `electron-builder`; aquí defines el nombre del `.exe`, la versión, el ícono, y si quieres que sea portable o instalable.

---

### IMPRESIÓN NÁTICA ESC/POS (58 MM POR DEFECTO)

- `taquilla/electron/main/printing/` es TypeScript (`core/`, `infra/`, `documents/`, `types.ts`); `pnpm build:printing` lo compila con esbuild a CommonJS en `printing/dist/`, que es lo que carga `main.cjs`. Los imports relativos van sin extensión y `dist/package.json` fija `"type":"commonjs"`. Es la vía nativa: 58 mm / 32 columnas por defecto. La configuración se lee de `userData/printer-config.json` (`printerName`, `paper`, `columns`, `codePage`, `cut`, `feedLines`, `cutPerBlock`); los valores ausentes o inválidos usan los predeterminados. Tests con `pnpm test:printing` (build + `node --test`).
- **Configuración desde la app**: el encabezado (`MainLayout.astro`) tiene un botón de impresora que abre el modal de configuración. Ahí se elige impresora y papel (58/80 mm), se vuelve a detectar y se puede imprimir una prueba diagnóstica. Al entrar con la impresora sin configurar: cero o varias impresoras abren el modal; una sola térmica se autoguarda en 58 mm; una de oficina se marca como no compatible y **nunca** se guarda automáticamente.
- **Fuente única**: `userData/printer-config.json` es la única fuente de configuración. No se leen variables de entorno de impresión. El guardado valida el nombre contra las impresoras enumeradas y escribe con `temp + rename` (atómico); los fallos devuelven `E_CONFIG_WRITE_FAILED`.
- **IPC**: `print:list-printers`, `print:get-config`, `print:set-config` y `print:test` exponen la configuración al renderer; `print-ticket`, `print-cierre` y `print-reporte` siguen siendo los canales de impresión de documentos.
- **Fallos visibles**: `window.showPrintFailure` (`MainLayout.astro`) centraliza el aviso. `E_PRINTER_UNCONFIGURED` y `E_PRINTER_NOT_FOUND` ofrecen «Configurar impresora»; el resto muestra el mensaje. En la venta, el ticket creado y el snapshot `ultimoTicket` se conservan aunque la impresión falle.
- **Transporte**: en Windows los bytes ESC/POS se envían con `StartDocPrinter` (datatype `RAW`) + `WritePrinter` desde un helper C# compilado por PowerShell; en Linux/macOS se usa `electron-pos-printer` (`lp -o raw`). `PrintQueue.AddJob()` dependía del datatype del driver y descartaba ESC/POS en colas EMF/XPS. Los errores conservan los códigos `E_TRANSPORT_*` y no se reintenta automáticamente.
- **Límite de la verificación**: el E2E stubea los canales `print-*`; valida el payload y el flujo, no los bytes ESC/POS ni el driver. La prueba física en una térmica de 58 mm sigue siendo la validación final.


---

### GESTIÓN DEL MONOREPO (Consejos prácticos)

- **Git**: El `.gitignore` en la raíz debe incluir:
  ```gitignore
  backend/vendor/
  backend/.env
  backend/storage/
  taquilla/node_modules/
  taquilla/dist/
  taquilla/build/
  taquilla/.env
  ```
- **Dependencias**: No mezcles `composer` y `npm`. En el `README.md` explica que para iniciar:
  ```bash
  cd backend && composer install && php artisan migrate
  cd ../taquilla && npm install && npm run build && npm run electron:build
  ```
- **Comunicación entre Astro y Electron**:
  - El `package.json` de `taquilla/` tendrá scripts como:
    ```json
    "scripts": {
      "dev": "astro dev",
      "build": "astro build",
      "electron:dev": "npm run build && electron .",
      "electron:build": "npm run build && electron-builder"
    }
    ```

Esta estructura te permite trabajar de forma aislada (el equipo de backend puede ignorar la carpeta `taquilla/` y viceversa), pero manteniendo todo el código fuente centralizado en un solo repositorio para facilitar el despliegue y la trazabilidad.

¿Necesitas que profundice en el contenido de algún archivo específico, como el `PluginServiceProvider` o el `preload.js`?
