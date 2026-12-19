#!/usr/bin/env bash
# Crea los roles de base de datos de lotto-app y aplica sus privilegios.
#
# Es el paso de bootstrap que debe correr una cuenta con SUPERUSER (el usuario
# de la imagen de PostgreSQL, o el que se use para administrar el motor). Las
# migraciones no crean roles: solo conceden privilegios sobre el esquema.
#
# Uso (desde el host, con el directorio montado dentro del contenedor):
#
#   docker exec -i \
#     -e DB_APP_PASSWORD=... -e DB_MIGRATIONS_PASSWORD=... -e DB_RETENTION_PASSWORD=... \
#     lotto_postgres_prod bash /opt/lotto-sql/crear_roles_de_postgres.sh
#
# También sirve como script de inicialización de un volumen vacío:
# /docker-entrypoint-initdb.d/10-lotto-roles.sh, con los .sql en /opt/lotto-sql.
#
# Variables de conexión: PGHOST, PGPORT, PGDATABASE, PGUSER, PGPASSWORD
# (las de libpq; por defecto, socket local del contenedor).
# Variables de negocio: DB_APP_ROLE, DB_MIGRATIONS_ROLE, DB_RETENTION_ROLE
# (opcionales, con los nombres por defecto de config/database.php).

set -euo pipefail

if [ -n "${BASH_SOURCE[0]:-}" ] && [ -f "$(dirname "${BASH_SOURCE[0]}")/database_user_grants.sql" ]; then
    script_dir="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
else
    script_dir="${SQL_DIR:-/opt/lotto-sql}"
fi

# Dentro de /docker-entrypoint-initdb.d la imagen ya exporta POSTGRES_USER y
# POSTGRES_DB: se usan como conexión por defecto si no vienen de libpq.
export PGUSER="${PGUSER:-${POSTGRES_USER:-postgres}}"
export PGDATABASE="${PGDATABASE:-${POSTGRES_DB:-postgres}}"

rol_app="${DB_APP_ROLE:-lotto_app}"
rol_migraciones="${DB_MIGRATIONS_ROLE:-lotto_migraciones}"
rol_retencion="${DB_RETENTION_ROLE:-lotto_retencion}"

faltantes=()

for variable in DB_APP_PASSWORD DB_MIGRATIONS_PASSWORD DB_RETENTION_PASSWORD; do
    if [ -z "${!variable:-}" ]; then
        faltantes+=("$variable")
    fi
done

if [ "${#faltantes[@]}" -gt 0 ]; then
    echo "Faltan contraseñas de los roles: ${faltantes[*]}" >&2
    echo "Las tres cuentas se crean con contraseña: la de aplicación no debe quedar vacía." >&2
    exit 1
fi

psql_base=(psql --set ON_ERROR_STOP=1 --quiet --no-psqlrc)

"${psql_base[@]}" \
    --set rol_app="$rol_app" \
    --set rol_migraciones="$rol_migraciones" \
    --set rol_retencion="$rol_retencion" \
    --set password_app="$DB_APP_PASSWORD" \
    --set password_migraciones="$DB_MIGRATIONS_PASSWORD" \
    --set password_retencion="$DB_RETENTION_PASSWORD" \
    --file "$script_dir/roles_de_base_de_datos.sql"

"${psql_base[@]}" \
    --set rol_app="$rol_app" \
    --set rol_migraciones="$rol_migraciones" \
    --set rol_retencion="$rol_retencion" \
    --file "$script_dir/database_user_grants.sql"

"${psql_base[@]}" \
    --set rol_app="$rol_app" \
    --set rol_retencion="$rol_retencion" \
    --file "$script_dir/audit_events_grants.sql"

echo "Roles y privilegios aplicados: $rol_app, $rol_migraciones, $rol_retencion."
