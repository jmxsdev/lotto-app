#!/usr/bin/env bash
# Verificador de privilegios por rol de lotto-app (PostgreSQL).
#
# El verificador histórico de MySQL (procedures, SHOW GRANTS, catálogos
# information_schema de MySQL) quedó obsoleto: los privilegios ahora se
# comprueban conectándose con cada rol y ejecutando de verdad lo que debe
# permitirse y lo que debe denegarse.
#
# La implementación vive en `verificar_privilegios_de_roles.php`; este script
# solo la invoca con las variables de entorno del entorno.
#
# Uso:
#   DB_APP_PASSWORD=... DB_MIGRATIONS_PASSWORD=... DB_RETENTION_PASSWORD=... \
#   backend/database/sql/verify_database_user_grants.sh
#
# Variables de conexión: DB_HOST/PGHOST, DB_PORT/PGPORT, DB_DATABASE/PGDATABASE.
# Nombres de rol: DB_APP_ROLE, DB_MIGRATIONS_ROLE, DB_RETENTION_ROLE.

set -euo pipefail

script_dir="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

exec php "$script_dir/verificar_privilegios_de_roles.php" "$@"
