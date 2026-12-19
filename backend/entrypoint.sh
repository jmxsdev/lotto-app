#!/bin/bash
set -e

echo "🚀 Iniciando Lotto API..."
echo "   Entorno: ${APP_ENV:-production}"

# Generar .env desde variables de entorno
echo "📝 Generando .env..."
cat > /app/.env << EOF
APP_NAME=${APP_NAME:-lotto-app}
APP_ENV=${APP_ENV:-production}
APP_KEY=${APP_KEY}
APP_DEBUG=${APP_DEBUG:-false}
APP_URL=${APP_URL}
LOG_LEVEL=${LOG_LEVEL:-warning}
SESSION_SECURE_COOKIE=${SESSION_SECURE_COOKIE:-true}

DB_CONNECTION=${DB_CONNECTION:-pgsql}
DB_HOST=${DB_HOST}
DB_PORT=${DB_PORT:-5432}
DB_DATABASE=${DB_DATABASE}
DB_USERNAME=${DB_USERNAME}
DB_PASSWORD=${DB_PASSWORD}

# Cuenta de migraciones (DDL): la aplicación nunca migra con su propia cuenta.
DB_MIGRATIONS_USERNAME=${DB_MIGRATIONS_USERNAME:-lotto_migraciones}
DB_MIGRATIONS_PASSWORD=${DB_MIGRATIONS_PASSWORD}

# Cuenta de retención de auditoría (solo DELETE sobre audit_events).
DB_RETENTION_USERNAME=${DB_RETENTION_USERNAME:-lotto_retencion}
DB_RETENTION_PASSWORD=${DB_RETENTION_PASSWORD}

# Espera de bloqueo y de sentencia de la aplicación (ms).
DB_LOCK_TIMEOUT=${DB_LOCK_TIMEOUT:-50000}
DB_STATEMENT_TIMEOUT=${DB_STATEMENT_TIMEOUT:-60000}

SESSION_DRIVER=${SESSION_DRIVER:-file}
SESSION_LIFETIME=120
CACHE_STORE=${CACHE_STORE:-file}
QUEUE_CONNECTION=${QUEUE_CONNECTION:-sync}
LOG_CHANNEL=${LOG_CHANNEL:-stderr}

BROADCAST_CONNECTION=log
FILESYSTEM_DISK=local

REDIS_HOST=${REDIS_HOST:-127.0.0.1}
REDIS_PORT=${REDIS_PORT:-6379}
REDIS_PASSWORD=${REDIS_PASSWORD:-null}

CORS_ALLOWED_ORIGINS=${CORS_ALLOWED_ORIGINS:-http://localhost:3000,http://localhost:4321,https://panel.gzuz.dev}
SANCTUM_STATEFUL_DOMAINS=${SANCTUM_STATEFUL_DOMAINS:-localhost}
EOF

# Migraciones — solo el contenedor API las ejecuta (Horizon y scheduler las omiten).
# Corren con la cuenta de migraciones: la de la aplicación no tiene DDL.
if [ "${RUN_HORIZON:-false}" != "true" ] && [ "${RUN_SCHEDULER:-false}" != "true" ]; then
    echo "📦 Ejecutando migraciones con la cuenta de migraciones..."
    php artisan migrate --force --database=migraciones

    # El sembrado NO es automático: una base recién creada queda vacía y el
    # deploy debe fallar antes de declarar OK. En pre-producción el reseed es
    # una decisión explícita del operador (RUN_SEEDERS=true).
    if [ "${RUN_SEEDERS:-false}" = "true" ]; then
        echo "🌱 Sembrando datos iniciales (RUN_SEEDERS=true)..."
        php artisan db:seed --force --database=migraciones --class=DatabaseSeeder 2>/dev/null || echo "   (ok)"
    else
        echo "🌱 Sin sembrado automático: la base debe llegar con sus datos (pg_restore) o con un reseed explícito."
    fi

    echo "🧹 Limpiando cache..."
    php artisan optimize:clear
fi

PORT=${PORT:-10000}

# Worker Horizon (colas)
if [ "${RUN_HORIZON:-false}" = "true" ]; then
    echo "🌐 Iniciando Horizon (worker de colas)..."
    exec php artisan horizon
fi

# Scheduler (agenda de resultados por fuente) — schedule:work en primer plano
if [ "${RUN_SCHEDULER:-false}" = "true" ]; then
    echo "Iniciando scheduler (schedule:work)..."
    exec php artisan schedule:work
fi

# API con FrankenPHP (servidor real con opcache).
# Nota: el modo worker requiere integración frankenphp_handle_request()/Octane
# (seguimiento pendiente); por ahora php-server por request.
echo "🌐 Iniciando FrankenPHP en 0.0.0.0:$PORT..."
exec /usr/local/bin/frankenphp php-server --root /app/public --listen 0.0.0.0:${PORT}
