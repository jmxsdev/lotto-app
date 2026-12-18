#!/usr/bin/env bash
#
# Executable verification for the database user grants of the application,
# the migrations and the read-only accounts.
#
# MySQL-specific: it relies on the additive MySQL grant model (there is no
# DENY statement), on `mysql.role_edges` and on the MySQL client.
#
# Modes:
#   verify_database_user_grants.sh                        full verification
#   verify_database_user_grants.sh --apply-grants         apply the grants only
#   verify_database_user_grants.sh --check-grant-coverage read-only coverage check
#
# Every credential comes from the environment and there is no fallback between
# accounts: a missing or empty variable aborts before any connection is opened
# and before any grant changes.
#
# The full verification runs against a disposable database that must not exist
# yet; it is created, migrated, probed and dropped by this script. Production
# databases must never be used here.
#
# Exit codes:
#   0  every probe passed (or the grants were applied)
#   1  a probe failed, or the grants could not be applied
#   2  the environment contract or a target guard aborted the run before any
#      connection was opened
#   3  a precondition is not met (server flag, missing database, missing
#      backend, existing accounts without an explicit acknowledgement)

set -uo pipefail

SELF="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/$(basename "${BASH_SOURCE[0]}")"
SCRIPT_DIR="$(dirname "$SELF")"
GRANTS_SQL="${DB_GRANTS_SQL:-$SCRIPT_DIR/database_user_grants.sql}"
BACKEND_DIR="${BACKEND_DIR:-$(cd "$SCRIPT_DIR/../.." && pwd)}"
CONTINUITY_TEST="${DB_VERIFY_CONTINUITY_TEST:-tests/Feature/AuditoriaIntegridadTest.php}"

MODE="verify"
if [ "${1:-}" = "--apply-grants" ]; then
    MODE="apply"
elif [ "${1:-}" = "--check-grant-coverage" ]; then
    MODE="coverage"
elif [ "${1:-}" = "--help" ] || [ "${1:-}" = "-h" ]; then
    cat <<'USAGE'
Usage:
  verify_database_user_grants.sh                        run the full verification
  verify_database_user_grants.sh --apply-grants         apply the grants and exit
  verify_database_user_grants.sh --check-grant-coverage check an existing database
                                                        read-only and exit

Required environment variables (no defaults, no fallback between accounts):
  DB_HOST, DB_DATABASE
  DB_USERNAME, DB_PASSWORD                         application account
  DB_MIGRATIONS_USERNAME, DB_MIGRATIONS_PASSWORD   migrations account
  DB_READONLY_USERNAME, DB_READONLY_PASSWORD       read-only account
  DB_RETENTION_USERNAME, DB_RETENTION_PASSWORD     audit retention account
  DB_ADMIN_USERNAME, DB_ADMIN_PASSWORD             administrator of the harness
                                                   (DB_ADMIN_PASSWORD may be empty
                                                   on a local test server)

Required by --apply-grants and --check-grant-coverage (they target an existing
database, so the target has to be named explicitly):
  DB_GRANTS_CONFIRM_DATABASE      must be equal to DB_DATABASE

Required by --apply-grants when a managed account already exists:
  DB_GRANTS_ROTATE_EXISTING_PASSWORDS=1
                                   acknowledges that the password of the existing
                                   accounts is replaced by the environment value
                                   and that the previous one cannot be recovered

Optional:
  DB_PORT                          defaults to 3306
  DB_ACCOUNT_HOST                  MySQL host part of the managed accounts, defaults to %
  DB_GRANTS_ALLOW_NON_LOCAL_HOST   set to 1 to let --apply-grants reach a DB_HOST
                                   that is not a loopback address
  DB_GRANTS_SNAPSHOT_FILE          path outside the repository where the grants
                                   snapshot taken before applying is kept
  DB_VERIFY_SEED_RETENTION_FIXTURE set to 1 to create the retention account when absent
  DB_VERIFY_ALLOW_EXISTING_ACCOUNTS set to 1 to accept managed accounts that already exist
  DB_SERVER_CONTAINER              container name recorded in the preconditions
  MYSQL_CLIENT                     path to a mysql client binary
  DB_CLIENT_IMAGE                  client image used when no client binary exists
  BACKEND_DIR                      Laravel backend used to migrate and to run the focused test,
                                   defaults to the backend directory of this repository

Exit codes: 0 ok, 1 a probe failed or the grants could not be applied,
2 the environment contract or a target guard aborted before connecting,
3 a precondition is not met.
USAGE
    exit 0
fi

# ---------------------------------------------------------------------------
# Fail-closed environment contract
# ---------------------------------------------------------------------------

REQUIRED_VARS=(
    DB_HOST
    DB_DATABASE
    DB_USERNAME
    DB_PASSWORD
    DB_MIGRATIONS_USERNAME
    DB_MIGRATIONS_PASSWORD
    DB_READONLY_USERNAME
    DB_READONLY_PASSWORD
    DB_RETENTION_USERNAME
    DB_RETENTION_PASSWORD
    DB_ADMIN_USERNAME
    DB_ADMIN_PASSWORD
)

# The administrator of the harness may legitimately have an empty password on a
# local test server; every other variable aborts when it is empty.
EMPTY_ALLOWED_VARS=(DB_ADMIN_PASSWORD)

is_empty_allowed() {
    local name
    for name in "${EMPTY_ALLOWED_VARS[@]}"; do
        [ "$name" = "$1" ] && return 0
    done
    return 1
}

die_env() {
    printf 'ERROR: missing or empty environment variable: %s\n' "$1" >&2
    printf 'No connection was opened and no grant was changed.\n' >&2
    exit 2
}

require_env() {
    local name
    for name in "$@"; do
        if [ -z "${!name+x}" ]; then
            die_env "$name"
        fi
        if [ -z "${!name}" ] && ! is_empty_allowed "$name"; then
            die_env "$name"
        fi
        case "${!name}" in
            *$'\n'*)
                printf 'ERROR: environment variable %s contains a line break, which is not supported.\n' "$name" >&2
                exit 2
                ;;
        esac
    done
}

require_env "${REQUIRED_VARS[@]}"

DB_PORT="${DB_PORT:-3306}"
DB_ACCOUNT_HOST="${DB_ACCOUNT_HOST:-%}"

# ---------------------------------------------------------------------------
# Target guards for the modes that work on an existing database
# ---------------------------------------------------------------------------

is_loopback_host() {
    case "$1" in
        localhost|127.*|::1|0:0:0:0:0:0:0:1) return 0 ;;
        *) return 1 ;;
    esac
}

if [ "$MODE" != "verify" ] && [ "${DB_GRANTS_CONFIRM_DATABASE:-}" != "$DB_DATABASE" ]; then
    printf 'ERROR: DB_GRANTS_CONFIRM_DATABASE debe ser igual a DB_DATABASE (%s) para confirmar la base destino.\n' "$DB_DATABASE" >&2
    printf 'No se abrió ninguna conexión y no se cambió ningún grant.\n' >&2
    exit 2
fi

if [ "$MODE" = "apply" ] && ! is_loopback_host "$DB_HOST" && [ "${DB_GRANTS_ALLOW_NON_LOCAL_HOST:-0}" != "1" ]; then
    printf 'ERROR: DB_HOST=%s no es una dirección local y --apply-grants modifica cuentas existentes.\n' "$DB_HOST" >&2
    printf 'Usá DB_GRANTS_ALLOW_NON_LOCAL_HOST=1 solo contra un servidor de prueba o dentro de una ventana de mantenimiento aprobada.\n' >&2
    printf 'No se abrió ninguna conexión y no se cambió ningún grant.\n' >&2
    exit 2
fi

# ---------------------------------------------------------------------------
# Scratch area outside the worktree
# ---------------------------------------------------------------------------

scratch_base="${SCRATCH_BASE:-/tmp/opencode}"
[ -d "$scratch_base" ] || scratch_base="${TMPDIR:-/tmp}"
scratch="$(mktemp -d "$scratch_base/database-user-grants-XXXXXX")"
chmod 700 "$scratch"

CREATED_DATABASES=()
CREATED_ACCOUNTS=()
CREATED_ROLES=()

cleanup() {
    local item
    if [ -n "${CLIENT_TRANSPORT:-}" ] && [ -f "${scratch:-}/$ADMIN_CNF" ]; then
        # An interrupted or failed run can leave the helper procedure of the
        # grants file in the target database; drop it before anything else. The
        # coverage check is read-only, so it never touches the database.
        if [ -n "${DB_DATABASE:-}" ] && [ "${MODE:-verify}" != "coverage" ]; then
            client_quiet "$ADMIN_CNF" "$DB_DATABASE" "DROP PROCEDURE IF EXISTS apply_database_user_grants;"
        fi
        for item in "${CREATED_ROLES[@]:-}"; do
            [ -n "$item" ] && client_quiet "$ADMIN_CNF" "" "DROP ROLE IF EXISTS \`$item\`;"
        done
        for item in "${CREATED_DATABASES[@]:-}"; do
            [ -n "$item" ] && client_quiet "$ADMIN_CNF" "" "DROP DATABASE IF EXISTS \`$item\`;"
        done
        for item in "${CREATED_ACCOUNTS[@]:-}"; do
            [ -n "$item" ] && client_quiet "$ADMIN_CNF" "" "DROP USER IF EXISTS $item;"
        done
    fi
    [ -n "${scratch:-}" ] && [ -d "$scratch" ] && rm -rf "$scratch"
    return 0
}
trap cleanup EXIT

# ---------------------------------------------------------------------------
# Client transport
# ---------------------------------------------------------------------------

CLIENT_TRANSPORT=""
CLIENT_BIN="${MYSQL_CLIENT:-}"
CLIENT_IMAGE="${DB_CLIENT_IMAGE:-mysql:8.4}"

detect_client() {
    if [ -n "$CLIENT_BIN" ]; then
        CLIENT_TRANSPORT="host"
        return 0
    fi
    if command -v mysql >/dev/null 2>&1; then
        CLIENT_BIN="$(command -v mysql)"
        CLIENT_TRANSPORT="host"
        return 0
    fi
    if command -v docker >/dev/null 2>&1; then
        CLIENT_TRANSPORT="docker"
        return 0
    fi
    printf 'ERROR: no mysql client available (set MYSQL_CLIENT or provide docker).\n' >&2
    return 1
}

cnf_escape() {
    local v="$1"
    v="${v//\\/\\\\}"
    v="${v//\"/\\\"}"
    printf '%s' "$v"
}

sql_escape() {
    local v="$1"
    v="${v//\\/\\\\}"
    v="${v//\'/\\\'}"
    printf '%s' "$v"
}

write_cnf() {
    # write_cnf <file> <user> <password> <host> <port>
    local file="$1" user="$2" pass="$3" host="$4" port="$5"
    (
        umask 077
        printf '[client]\nuser="%s"\npassword="%s"\nhost="%s"\nport="%s"\n' \
            "$(cnf_escape "$user")" "$(cnf_escape "$pass")" \
            "$(cnf_escape "$host")" "$(cnf_escape "$port")" >"$file"
    )
}

ADMIN_CNF="admin.cnf"
APP_CNF="application.cnf"
MIGRATIONS_CNF="migrations.cnf"
READONLY_CNF="readonly.cnf"
RETENTION_CNF="retention.cnf"

run_client() {
    # run_client <cnf basename> [client arguments...]
    local cnf="$1"
    shift
    if [ "$CLIENT_TRANSPORT" = "host" ]; then
        "$CLIENT_BIN" --defaults-extra-file="$scratch/$cnf" "$@"
    else
        docker run --rm -i --network host -v "$scratch:/scratch:ro" "$CLIENT_IMAGE" \
            mysql --defaults-extra-file="/scratch/$cnf" "$@"
    fi
}

SQL_STDOUT=""
SQL_STDERR=""
SQL_RC=0

sql_exec() {
    # sql_exec <cnf> <database or empty> <sql>
    local cnf="$1" db="$2" sql="$3"
    local args=(--batch --skip-column-names)
    [ -n "$db" ] && args+=("$db")
    args+=(-e "$sql")
    local err_file="$scratch/last.err"
    : >"$err_file"
    SQL_STDOUT="$(run_client "$cnf" "${args[@]}" </dev/null 2>"$err_file")"
    SQL_RC=$?
    SQL_STDERR="$(cat "$err_file")"
    return 0
}

sql_stdin() {
    # sql_stdin <cnf> <database or empty> <file>
    local cnf="$1" db="$2" file="$3"
    local args=(--batch --skip-column-names)
    [ -n "$db" ] && args+=("$db")
    local err_file="$scratch/last.err"
    : >"$err_file"
    SQL_STDOUT="$(run_client "$cnf" "${args[@]}" <"$file" 2>"$err_file")"
    SQL_RC=$?
    SQL_STDERR="$(cat "$err_file")"
    return 0
}

client_quiet() {
    sql_exec "$@"
}

sql_error_code() {
    printf '%s' "$SQL_STDERR" | grep -oE 'ERROR [0-9]+' | head -n1 | awk '{print $2}'
}

sql_error_text() {
    printf '%s' "$SQL_STDERR" | head -n1
}

# ---------------------------------------------------------------------------
# Reporting
# ---------------------------------------------------------------------------

PROBES_PASSED=0
PROBES_FAILED=0
NOTES=()

report_pass() {
    PROBES_PASSED=$((PROBES_PASSED + 1))
    printf 'PASS  %s\n' "$1"
}

report_fail() {
    PROBES_FAILED=$((PROBES_FAILED + 1))
    printf 'FAIL  %s\n' "$1"
    [ -n "${2:-}" ] && printf '      %s\n' "$2"
}

report_note() {
    NOTES+=("$1")
    printf 'NOTE  %s\n' "$1"
}

report_precondition() {
    printf 'PRECONDITION  %s\n' "$1"
}

assert_zero() {
    # assert_zero <label> <sql>
    sql_exec "$ADMIN_CNF" "" "$2"
    local value="${SQL_STDOUT//[$'\t\r\n ']/}"
    if [ "$SQL_RC" -eq 0 ] && [ "$value" = "0" ]; then
        report_pass "$1"
    else
        report_fail "$1" "observado: $SQL_STDOUT $(sql_error_text)"
    fi
}

assert_equal() {
    # assert_equal <label> <sql> <expected>
    sql_exec "$ADMIN_CNF" "" "$2"
    local value="${SQL_STDOUT//[$'\t\r\n ']/}"
    if [ "$SQL_RC" -eq 0 ] && [ "$value" = "$3" ]; then
        report_pass "$1"
    else
        report_fail "$1" "esperado $3, observado ${value:-$(sql_error_text)}"
    fi
}

# ---------------------------------------------------------------------------
# Probe helpers
# ---------------------------------------------------------------------------

probe_allowed() {
    # probe_allowed <label> <cnf> <db> <sql>
    local label="$1" cnf="$2" db="$3" sql="$4"
    sql_exec "$cnf" "$db" "$sql"
    if [ "$SQL_RC" -eq 0 ]; then
        report_pass "$label"
    else
        report_fail "$label" "esperado éxito, observado $(sql_error_code): $(sql_error_text)"
    fi
}

probe_denied() {
    # probe_denied <label> <cnf> <db> <sql> <expected codes, comma separated>
    local label="$1" cnf="$2" db="$3" sql="$4" expected="$5"
    sql_exec "$cnf" "$db" "$sql"
    local code
    code="$(sql_error_code)"
    if [ "$SQL_RC" -ne 0 ] && [ -n "$code" ] && [[ ",$expected," == *",$code,"* ]]; then
        report_pass "$label (error $code)"
    else
        report_fail "$label" "esperado uno de [$expected], observado rc=$SQL_RC code=${code:-none}: $(sql_error_text)"
    fi
}

probe_granted_or_stopped_by_trigger() {
    # The statement must not be rejected by the privilege layer. The append-only
    # triggers may still stop it, which proves the privilege was granted; any
    # other error (including an unparsed one) is a failure, never a pass.
    local label="$1" cnf="$2" db="$3" sql="$4"
    sql_exec "$cnf" "$db" "$sql"
    local code
    code="$(sql_error_code)"
    if [ "$SQL_RC" -eq 0 ]; then
        report_pass "$label (ejecutado)"
    elif [ "$code" = "1644" ]; then
        report_pass "$label (privilegio concedido; el trigger append-only detuvo la sentencia con 1644)"
    else
        report_fail "$label" "esperado rc=0 o el SIGNAL 1644 del trigger, observado rc=$SQL_RC code=${code:-none}: $(sql_error_text)"
    fi
}

# ---------------------------------------------------------------------------
# Account helpers
# ---------------------------------------------------------------------------

grantee_literal() {
    # SQL string literal that matches information_schema.GRANTEE, which stores
    # the account as the text 'user'@'host'.
    local raw
    raw="$(printf "'%s'@'%s'" "$1" "$2")"
    printf "'%s'" "$(sql_escape "$raw")"
}

account_literal() {
    printf "'%s'@'%s'" "$(sql_escape "$1")" "$(sql_escape "$2")"
}

account_exists() {
    sql_exec "$ADMIN_CNF" "" "SELECT COUNT(*) FROM mysql.user WHERE user = '$(sql_escape "$1")' AND host = '$(sql_escape "$2")';"
    [ "${SQL_STDOUT//[$'\t\r\n ']/}" = "0" ] && return 1
    return 0
}

show_grants() {
    sql_exec "$ADMIN_CNF" "" "SHOW GRANTS FOR $(account_literal "$1" "$2");"
    printf '%s\n' "$SQL_STDOUT" | sed '/^$/d' | sort
}

managed_accounts() {
    printf '%s %s\n' "$DB_USERNAME" "$DB_ACCOUNT_HOST"
    printf '%s %s\n' "$DB_MIGRATIONS_USERNAME" "$DB_ACCOUNT_HOST"
    printf '%s %s\n' "$DB_READONLY_USERNAME" "$DB_ACCOUNT_HOST"
}

managed_grants_snapshot() {
    # One line per managed account: the current grants, or the fact that the
    # account does not exist yet. This is the record a recovery needs when a run
    # is interrupted between the revoke and the grant statements.
    local user host
    while read -r user host; do
        if account_exists "$user" "$host"; then
            printf -- '-- %s@%s\n' "$user" "$host"
            show_grants "$user" "$host"
        else
            printf -- '-- %s@%s no existe todavia\n' "$user" "$host"
        fi
    done < <(managed_accounts)
}

existing_managed_accounts() {
    local user host
    while read -r user host; do
        if account_exists "$user" "$host"; then
            printf '%s@%s\n' "$user" "$host"
        fi
    done < <(managed_accounts)
}

# ---------------------------------------------------------------------------
# Grant coverage of a database (read-only)
# ---------------------------------------------------------------------------

coverage_assertions() {
    local app_grantee migrations_grantee readonly_grantee managed_grantees
    app_grantee="$(grantee_literal "$DB_USERNAME" "$DB_ACCOUNT_HOST")"
    migrations_grantee="$(grantee_literal "$DB_MIGRATIONS_USERNAME" "$DB_ACCOUNT_HOST")"
    readonly_grantee="$(grantee_literal "$DB_READONLY_USERNAME" "$DB_ACCOUNT_HOST")"
    managed_grantees="$app_grantee, $migrations_grantee, $readonly_grantee"

    assert_zero "no queda el procedimiento auxiliar en la base destino" \
        "SELECT COUNT(*) FROM information_schema.routines WHERE routine_schema = '$(sql_escape "$DB_DATABASE")' AND routine_name = 'apply_database_user_grants';"

    assert_zero "ninguna cuenta gestionada tiene privilegios globales fuera de USAGE" \
        "SELECT COUNT(*) FROM information_schema.USER_PRIVILEGES WHERE GRANTEE IN ($managed_grantees) AND PRIVILEGE_TYPE <> 'USAGE';"

    assert_zero "ninguna cuenta gestionada tiene privilegios sobre otra base" \
        "SELECT COUNT(*) FROM information_schema.SCHEMA_PRIVILEGES WHERE GRANTEE IN ($managed_grantees) AND TABLE_SCHEMA <> '$(sql_escape "$DB_DATABASE")';"

    assert_zero "ninguna cuenta gestionada tiene privilegios de tabla fuera de la base destino" \
        "SELECT COUNT(*) FROM information_schema.TABLE_PRIVILEGES WHERE GRANTEE IN ($managed_grantees) AND TABLE_SCHEMA <> '$(sql_escape "$DB_DATABASE")';"

    assert_zero "mysql.role_edges vacío para las cuentas gestionadas" \
        "SELECT COUNT(*) FROM mysql.role_edges WHERE CONCAT(QUOTE(TO_USER), '@', QUOTE(TO_HOST)) IN ($managed_grantees);"

    assert_equal "la cuenta de aplicación tiene exactamente SELECT e INSERT a nivel de base" \
        "SELECT COUNT(*) FROM information_schema.SCHEMA_PRIVILEGES WHERE GRANTEE = $app_grantee AND TABLE_SCHEMA = '$(sql_escape "$DB_DATABASE")' AND PRIVILEGE_TYPE IN ('SELECT','INSERT');" \
        "2"

    assert_zero "la cuenta de aplicación no tiene otros privilegios a nivel de base" \
        "SELECT COUNT(*) FROM information_schema.SCHEMA_PRIVILEGES WHERE GRANTEE = $app_grantee AND PRIVILEGE_TYPE NOT IN ('SELECT','INSERT');"

    assert_zero "la cuenta de aplicación no tiene privilegios de tabla sobre audit_events" \
        "SELECT COUNT(*) FROM information_schema.TABLE_PRIVILEGES WHERE GRANTEE = $app_grantee AND TABLE_SCHEMA = '$(sql_escape "$DB_DATABASE")' AND TABLE_NAME = 'audit_events';"

    assert_zero "la cuenta de aplicación tiene UPDATE y DELETE en todas las demás tablas" \
        "SELECT COUNT(*) FROM information_schema.tables t WHERE t.table_schema = '$(sql_escape "$DB_DATABASE")' AND t.table_type = 'BASE TABLE' AND t.table_name <> 'audit_events' AND (SELECT COUNT(*) FROM information_schema.TABLE_PRIVILEGES p WHERE p.GRANTEE = $app_grantee AND p.TABLE_SCHEMA = t.table_schema AND p.TABLE_NAME = t.table_name AND p.PRIVILEGE_TYPE IN ('UPDATE','DELETE')) <> 2;"

    assert_zero "la cuenta de aplicación no tiene privilegios de tabla fuera de UPDATE y DELETE" \
        "SELECT COUNT(*) FROM information_schema.TABLE_PRIVILEGES WHERE GRANTEE = $app_grantee AND PRIVILEGE_TYPE NOT IN ('UPDATE','DELETE');"

    assert_equal "la cuenta de solo lectura tiene únicamente SELECT a nivel de base" \
        "SELECT COUNT(*) FROM information_schema.SCHEMA_PRIVILEGES WHERE GRANTEE = $readonly_grantee AND TABLE_SCHEMA = '$(sql_escape "$DB_DATABASE")' AND PRIVILEGE_TYPE = 'SELECT';" \
        "1"

    assert_zero "la cuenta de solo lectura no tiene privilegios de tabla" \
        "SELECT COUNT(*) FROM information_schema.TABLE_PRIVILEGES WHERE GRANTEE = $readonly_grantee;"

    assert_zero "la cuenta de migraciones no tiene DROP a nivel de base" \
        "SELECT COUNT(*) FROM information_schema.SCHEMA_PRIVILEGES WHERE GRANTEE = $migrations_grantee AND PRIVILEGE_TYPE = 'DROP';"

    assert_zero "la cuenta de migraciones no tiene privilegios de rutinas ni de eventos" \
        "SELECT COUNT(*) FROM information_schema.SCHEMA_PRIVILEGES WHERE GRANTEE = $migrations_grantee AND PRIVILEGE_TYPE IN ('EXECUTE','CREATE ROUTINE','ALTER ROUTINE','EVENT');"

    assert_zero "la cuenta de migraciones tiene DROP de tabla en todas las tablas de la base" \
        "SELECT COUNT(*) FROM information_schema.tables t WHERE t.table_schema = '$(sql_escape "$DB_DATABASE")' AND t.table_type = 'BASE TABLE' AND (SELECT COUNT(*) FROM information_schema.TABLE_PRIVILEGES p WHERE p.GRANTEE = $migrations_grantee AND p.TABLE_SCHEMA = t.table_schema AND p.TABLE_NAME = t.table_name AND p.PRIVILEGE_TYPE = 'DROP') <> 1;"

    assert_zero "la cuenta de migraciones no tiene privilegios de tabla fuera de DROP" \
        "SELECT COUNT(*) FROM information_schema.TABLE_PRIVILEGES WHERE GRANTEE = $migrations_grantee AND PRIVILEGE_TYPE <> 'DROP';"

    assert_equal "la cuenta de migraciones conserva CREATE, ALTER, INDEX y TRIGGER a nivel de base" \
        "SELECT COUNT(*) FROM information_schema.SCHEMA_PRIVILEGES WHERE GRANTEE = $migrations_grantee AND TABLE_SCHEMA = '$(sql_escape "$DB_DATABASE")' AND PRIVILEGE_TYPE IN ('CREATE','ALTER','INDEX','TRIGGER');" \
        "4"
}

# ---------------------------------------------------------------------------
# Grants application (wrapper around the versioned SQL file)
# ---------------------------------------------------------------------------

write_grants_prelude() {
    local file="$1"
    {
        printf "SET @app_user = '%s';\n" "$(sql_escape "$DB_USERNAME")"
        printf "SET @app_host = '%s';\n" "$(sql_escape "$DB_ACCOUNT_HOST")"
        printf "SET @app_password = '%s';\n" "$(sql_escape "$DB_PASSWORD")"
        printf "SET @migrations_user = '%s';\n" "$(sql_escape "$DB_MIGRATIONS_USERNAME")"
        printf "SET @migrations_host = '%s';\n" "$(sql_escape "$DB_ACCOUNT_HOST")"
        printf "SET @migrations_password = '%s';\n" "$(sql_escape "$DB_MIGRATIONS_PASSWORD")"
        printf "SET @readonly_user = '%s';\n" "$(sql_escape "$DB_READONLY_USERNAME")"
        printf "SET @readonly_host = '%s';\n" "$(sql_escape "$DB_ACCOUNT_HOST")"
        printf "SET @readonly_password = '%s';\n" "$(sql_escape "$DB_READONLY_PASSWORD")"
        printf "SET @database = '%s';\n" "$(sql_escape "$DB_DATABASE")"
    } >"$file"
    chmod 600 "$file"
}

apply_grants() {
    local prelude="$scratch/grants_prelude.sql"
    local combined="$scratch/grants_combined.sql"
    write_grants_prelude "$prelude"
    cat "$prelude" "$GRANTS_SQL" >"$combined"
    chmod 600 "$combined"
    sql_stdin "$ADMIN_CNF" "$DB_DATABASE" "$combined"
    if [ "$SQL_RC" -ne 0 ]; then
        printf 'ERROR: no se pudieron aplicar los grants: %s\n' "$(sql_error_text)" >&2
        # The helper procedure may survive an aborted run; drop it so the target
        # database keeps no leftover object.
        sql_exec "$ADMIN_CNF" "$DB_DATABASE" "DROP PROCEDURE IF EXISTS apply_database_user_grants;"
        return 1
    fi
    return 0
}

# ---------------------------------------------------------------------------
# Apply mode
# ---------------------------------------------------------------------------

if [ "$MODE" = "apply" ]; then
    detect_client || exit 2
    write_cnf "$scratch/$ADMIN_CNF" "$DB_ADMIN_USERNAME" "$DB_ADMIN_PASSWORD" "$DB_HOST" "$DB_PORT"
    write_cnf "$scratch/$APP_CNF" "$DB_USERNAME" "$DB_PASSWORD" "$DB_HOST" "$DB_PORT"
    write_cnf "$scratch/$MIGRATIONS_CNF" "$DB_MIGRATIONS_USERNAME" "$DB_MIGRATIONS_PASSWORD" "$DB_HOST" "$DB_PORT"
    write_cnf "$scratch/$READONLY_CNF" "$DB_READONLY_USERNAME" "$DB_READONLY_PASSWORD" "$DB_HOST" "$DB_PORT"

    sql_exec "$ADMIN_CNF" "" "SELECT VERSION();"
    if [ "$SQL_RC" -ne 0 ]; then
        printf 'ERROR: no se pudo conectar como administrador: %s\n' "$(sql_error_text)" >&2
        exit 1
    fi
    printf 'server: %s\n' "$SQL_STDOUT"

    sql_exec "$ADMIN_CNF" "" "SELECT COUNT(*) FROM information_schema.schemata WHERE schema_name = '$(sql_escape "$DB_DATABASE")';"
    if [ "${SQL_STDOUT//[$'\t\r\n ']/}" != "1" ]; then
        printf 'ERROR: la base destino %s no existe; no se aplicó ningún grant.\n' "$DB_DATABASE" >&2
        exit 3
    fi
    if [ ! -f "$GRANTS_SQL" ]; then
        printf 'ERROR: no existe el archivo de grants %s.\n' "$GRANTS_SQL" >&2
        exit 3
    fi

    # Snapshot of the current grants: the record a recovery needs when the run
    # is interrupted between the revoke and the grant statements.
    printf '== Snapshot previo de grants ==\n'
    snapshot_before="$(managed_grants_snapshot)"
    printf '%s\n' "$snapshot_before"
    printf '%s\n' "$snapshot_before" >"$scratch/grants_before.sql"
    chmod 600 "$scratch/grants_before.sql"
    if [ -n "${DB_GRANTS_SNAPSHOT_FILE:-}" ]; then
        printf '%s\n' "$snapshot_before" >"$DB_GRANTS_SNAPSHOT_FILE"
        chmod 600 "$DB_GRANTS_SNAPSHOT_FILE"
        printf 'snapshot previo guardado en %s\n' "$DB_GRANTS_SNAPSHOT_FILE"
    else
        printf 'snapshot previo disponible en esta salida (DB_GRANTS_SNAPSHOT_FILE lo conserva en un archivo).\n'
    fi

    existing_accounts="$(existing_managed_accounts)"
    if [ -n "$existing_accounts" ]; then
        if [ "${DB_GRANTS_ROTATE_EXISTING_PASSWORDS:-0}" != "1" ]; then
            printf 'ERROR: ya existen cuentas gestionadas y esta corrida reemplaza su contraseña:\n' >&2
            printf '%s\n' "$existing_accounts" | sed 's/^/  - /' >&2
            printf 'La contraseña anterior no se puede recuperar (MySQL guarda solo el hash).\n' >&2
            printf 'Re-ejecutá con DB_GRANTS_ROTATE_EXISTING_PASSWORDS=1 dentro de una ventana de mantenimiento.\n' >&2
            printf 'No se cambió ningún grant.\n' >&2
            exit 3
        fi
        printf 'AVISO: esta corrida fija la contraseña de las cuentas existentes al valor de las variables de entorno:\n'
        printf '%s\n' "$existing_accounts" | sed 's/^/  - /'
        printf 'AVISO: la contraseña anterior de esas cuentas no se puede recuperar; actualizá la configuración de la app en la misma ventana.\n'
    else
        printf 'las tres cuentas gestionadas se crean en esta corrida con la contraseña de las variables de entorno.\n'
    fi

    apply_grants || exit 1
    printf 'grants aplicados sobre %s para las cuentas %s, %s y %s.\n' \
        "$DB_DATABASE" "$DB_USERNAME" "$DB_MIGRATIONS_USERNAME" "$DB_READONLY_USERNAME"
    printf 'Recuperación: si esta corrida se interrumpió, re-ejecutá el mismo comando; el script es convergente.\n'
    exit 0
fi

# ---------------------------------------------------------------------------
# Coverage mode: read-only check of an existing database
# ---------------------------------------------------------------------------

if [ "$MODE" = "coverage" ]; then
    detect_client || exit 2
    write_cnf "$scratch/$ADMIN_CNF" "$DB_ADMIN_USERNAME" "$DB_ADMIN_PASSWORD" "$DB_HOST" "$DB_PORT"

    sql_exec "$ADMIN_CNF" "" "SELECT VERSION();"
    if [ "$SQL_RC" -ne 0 ]; then
        printf 'ERROR: no se pudo conectar como administrador: %s\n' "$(sql_error_text)" >&2
        exit 1
    fi
    printf 'server: %s\n' "$SQL_STDOUT"

    sql_exec "$ADMIN_CNF" "" "SELECT COUNT(*) FROM information_schema.schemata WHERE schema_name = '$(sql_escape "$DB_DATABASE")';"
    if [ "${SQL_STDOUT//[$'\t\r\n ']/}" != "1" ]; then
        printf 'ERROR: la base destino %s no existe; no hay nada que verificar.\n' "$DB_DATABASE" >&2
        exit 3
    fi

    printf '== Cobertura de grants sobre %s (solo lectura) ==\n' "$DB_DATABASE"
    coverage_assertions

    printf '\nsondas en verde: %d\n' "$PROBES_PASSED"
    printf 'sondas en rojo: %d\n' "$PROBES_FAILED"
    if [ "$PROBES_FAILED" -ne 0 ]; then
        printf 'Hay tablas o cuentas fuera de la matriz: re-aplicá los grants y volvé a ejecutar esta comprobación.\n' >&2
        exit 1
    fi
    exit 0
fi

# ---------------------------------------------------------------------------
# Verification mode: preconditions
# ---------------------------------------------------------------------------

printf '== Precondiciones ==\n'

detect_client || exit 2
report_precondition "transporte del cliente: $CLIENT_TRANSPORT"

write_cnf "$scratch/$ADMIN_CNF" "$DB_ADMIN_USERNAME" "$DB_ADMIN_PASSWORD" "$DB_HOST" "$DB_PORT"
write_cnf "$scratch/$APP_CNF" "$DB_USERNAME" "$DB_PASSWORD" "$DB_HOST" "$DB_PORT"
write_cnf "$scratch/$MIGRATIONS_CNF" "$DB_MIGRATIONS_USERNAME" "$DB_MIGRATIONS_PASSWORD" "$DB_HOST" "$DB_PORT"
write_cnf "$scratch/$READONLY_CNF" "$DB_READONLY_USERNAME" "$DB_READONLY_PASSWORD" "$DB_HOST" "$DB_PORT"
write_cnf "$scratch/$RETENTION_CNF" "$DB_RETENTION_USERNAME" "$DB_RETENTION_PASSWORD" "$DB_HOST" "$DB_PORT"

if [ -n "${DB_SERVER_CONTAINER:-}" ] && command -v docker >/dev/null 2>&1; then
    container_image="$(docker inspect "$DB_SERVER_CONTAINER" --format '{{.Config.Image}}' 2>/dev/null || printf 'desconocida')"
    report_precondition "contenedor del servidor: $DB_SERVER_CONTAINER (imagen $container_image)"
fi

sql_exec "$ADMIN_CNF" "" "SELECT CONCAT(VERSION(), ' | host ', @@hostname, ' | puerto ', @@port, ' | log_bin ', @@log_bin, ' | log_bin_trust_function_creators ', @@log_bin_trust_function_creators, ' | partial_revokes ', @@partial_revokes);"
if [ "$SQL_RC" -ne 0 ]; then
    printf 'ERROR: no se pudo conectar al servidor de prueba: %s\n' "$(sql_error_text)" >&2
    exit 1
fi
server_preconditions="$SQL_STDOUT"
report_precondition "servidor: $server_preconditions"

sql_exec "$ADMIN_CNF" "" "SELECT @@log_bin_trust_function_creators;"
trust_flag="${SQL_STDOUT//[$'\t\r\n ']/}"
if [ "$trust_flag" != "1" ]; then
    printf 'PRECONDICIÓN NO CUMPLIDA: log_bin_trust_function_creators=%s.\n' "$trust_flag" >&2
    printf 'El rol de migraciones no puede crear los triggers append-only (error 1419).\n' >&2
    printf 'La verificación no continúa y no declara PASS.\n' >&2
    exit 3
fi

if [ ! -f "$GRANTS_SQL" ]; then
    printf 'PRECONDICIÓN NO CUMPLIDA: no existe el archivo de grants %s.\n' "$GRANTS_SQL" >&2
    exit 3
fi
report_precondition "archivo de grants: $GRANTS_SQL"

if [ ! -f "$BACKEND_DIR/artisan" ] || [ ! -f "$BACKEND_DIR/vendor/autoload.php" ]; then
    printf 'PRECONDICIÓN NO CUMPLIDA: %s no tiene artisan y vendor disponibles para migrar.\n' "$BACKEND_DIR" >&2
    exit 3
fi
report_precondition "backend: $BACKEND_DIR (php $(php -r 'echo PHP_VERSION;'))"

if [ ! -f "$BACKEND_DIR/.env" ]; then
    printf 'PRECONDICIÓN NO CUMPLIDA: %s no tiene .env; la sonda de continuidad necesita las credenciales vigentes de la app.\n' "$BACKEND_DIR" >&2
    exit 3
fi

sql_exec "$ADMIN_CNF" "" "SELECT COUNT(*) FROM information_schema.schemata WHERE schema_name = '$(sql_escape "$DB_DATABASE")';"
if [ "${SQL_STDOUT//[$'\t\r\n ']/}" != "0" ]; then
    printf 'ERROR: la base %s ya existe; la verificación exige una base desechable que no exista.\n' "$DB_DATABASE" >&2
    exit 1
fi

while read -r user host; do
    if account_exists "$user" "$host"; then
        if [ "${DB_VERIFY_ALLOW_EXISTING_ACCOUNTS:-0}" != "1" ]; then
            printf 'ERROR: la cuenta gestionada %s@%s ya existe; la verificación no toca cuentas preexistentes.\n' "$user" "$host" >&2
            printf 'Usá DB_VERIFY_ALLOW_EXISTING_ACCOUNTS=1 si esa cuenta es desechable.\n' >&2
            exit 1
        fi
        printf 'cuenta gestionada preexistente: %s@%s (no se elimina al cerrar)\n' "$user" "$host"
    else
        CREATED_ACCOUNTS+=("$(account_literal "$user" "$host")")
    fi
done < <(managed_accounts)

# ---------------------------------------------------------------------------
# Harness setup
# ---------------------------------------------------------------------------

# The verification re-invokes itself (coverage check and fail-closed probes), so
# the guards that only make sense against a live environment are satisfied here:
# the accounts of this harness are disposable and their password is the value of
# the environment variables.
export DB_GRANTS_CONFIRM_DATABASE="$DB_DATABASE"
export DB_GRANTS_ROTATE_EXISTING_PASSWORDS=1
export DB_GRANTS_ALLOW_NON_LOCAL_HOST=1

printf '\n== Preparación del harness ==\n'

OTHER_DATABASE="${DB_DATABASE}_other"
CONTINUITY_DATABASE="${DB_DATABASE}_continuity"
PROBE_TABLE="database_user_grants_probe"
PROBE_TABLE_CREATED="database_user_grants_probe_created_by_migrations"
PROBE_ROLE="database_user_grants_probe_role"

for db in "$DB_DATABASE" "$OTHER_DATABASE" "$CONTINUITY_DATABASE"; do
    sql_exec "$ADMIN_CNF" "" "CREATE DATABASE \`$db\`;"
    if [ "$SQL_RC" -ne 0 ]; then
        printf 'ERROR: no se pudo crear la base %s: %s\n' "$db" "$(sql_error_text)" >&2
        exit 1
    fi
    CREATED_DATABASES+=("$db")
    printf 'base desechable creada: %s\n' "$db"
done

# Bootstrap run: creates the managed accounts so the migrations role can migrate.
printf 'AVISO: el harness fija la contraseña de las tres cuentas desechables al valor de las variables de entorno en cada corrida de grants.\n'
apply_grants || exit 1
printf 'grants de arranque aplicados sobre la base vacía\n'

# Administrative bootstrap: a fresh migration drops tables created during the
# same run, and MySQL only allows that with a schema level DROP privilege.
# The operative grants run removes this excess again (convergence).
sql_exec "$ADMIN_CNF" "" "GRANT DROP ON \`$DB_DATABASE\`.* TO $(account_literal "$DB_MIGRATIONS_USERNAME" "$DB_ACCOUNT_HOST");"
if [ "$SQL_RC" -ne 0 ]; then
    printf 'ERROR: no se pudo aplicar el arranque administrativo: %s\n' "$(sql_error_text)" >&2
    exit 1
fi
printf 'arranque administrativo: DROP temporal sobre %s para migrar una base vacía\n' "$DB_DATABASE"

printf '\n== Migración con el rol de migraciones ==\n'
migration_output="$(
    cd "$BACKEND_DIR" &&
        env DB_CONNECTION=mysql \
            DB_HOST="$DB_HOST" DB_PORT="$DB_PORT" DB_DATABASE="$DB_DATABASE" \
            DB_USERNAME="$DB_MIGRATIONS_USERNAME" DB_PASSWORD="$DB_MIGRATIONS_PASSWORD" \
            php artisan migrate --force 2>&1
)"
migration_rc=$?
if [ "$migration_rc" -ne 0 ]; then
    printf 'FAIL  el rol de migraciones no pudo migrar la base desechable\n' >&2
    printf '%s\n' "$migration_output" | tail -n 30 >&2
    exit 1
fi
printf 'migración completa ejecutada por %s\n' "$DB_MIGRATIONS_USERNAME"

sql_exec "$ADMIN_CNF" "$DB_DATABASE" "SELECT trigger_name FROM information_schema.triggers WHERE trigger_schema = '$(sql_escape "$DB_DATABASE")' AND event_object_table = 'audit_events' AND event_manipulation = 'UPDATE' LIMIT 1;"
AUDIT_UPDATE_TRIGGER="${SQL_STDOUT//[$'\t\r\n ']/}"
if [ -z "$AUDIT_UPDATE_TRIGGER" ]; then
    printf 'ERROR: la migración no dejó el trigger append-only de UPDATE sobre audit_events.\n' >&2
    exit 1
fi
report_precondition "trigger append-only de UPDATE: $AUDIT_UPDATE_TRIGGER"

# Retention account: never managed by the grants file.
retention_created=0
if account_exists "$DB_RETENTION_USERNAME" "$DB_ACCOUNT_HOST"; then
    printf 'cuenta de retención preexistente: no se modifica\n'
else
    if [ "${DB_VERIFY_SEED_RETENTION_FIXTURE:-0}" != "1" ]; then
        printf 'PRECONDICIÓN NO CUMPLIDA: la cuenta de retención %s@%s no existe.\n' \
            "$DB_RETENTION_USERNAME" "$DB_ACCOUNT_HOST" >&2
        printf 'Usá DB_VERIFY_SEED_RETENTION_FIXTURE=1 para crearla como fixture del harness.\n' >&2
        exit 3
    fi
    sql_exec "$ADMIN_CNF" "" "CREATE USER $(account_literal "$DB_RETENTION_USERNAME" "$DB_ACCOUNT_HOST") IDENTIFIED BY '$(sql_escape "$DB_RETENTION_PASSWORD")';"
    if [ "$SQL_RC" -ne 0 ]; then
        printf 'ERROR: no se pudo crear el fixture de retención: %s\n' "$(sql_error_text)" >&2
        exit 1
    fi
    sql_exec "$ADMIN_CNF" "" "GRANT SELECT, DELETE ON \`$DB_DATABASE\`.\`audit_events\` TO $(account_literal "$DB_RETENTION_USERNAME" "$DB_ACCOUNT_HOST");"
    if [ "$SQL_RC" -ne 0 ]; then
        printf 'ERROR: no se pudo granting el fixture de retención: %s\n' "$(sql_error_text)" >&2
        exit 1
    fi
    CREATED_ACCOUNTS+=("$(account_literal "$DB_RETENTION_USERNAME" "$DB_ACCOUNT_HOST")")
    retention_created=1
    printf 'fixture del harness: cuenta de retención creada con SELECT/DELETE sobre audit_events\n'
fi

RETENTION_SNAPSHOT_BEFORE="$(show_grants "$DB_RETENTION_USERNAME" "$DB_ACCOUNT_HOST")"

sql_exec "$ADMIN_CNF" "$DB_DATABASE" "CREATE TABLE \`$PROBE_TABLE\` (id INT PRIMARY KEY, label VARCHAR(32) NOT NULL);"
if [ "$SQL_RC" -ne 0 ]; then
    printf 'ERROR: no se pudo crear la tabla de prueba: %s\n' "$(sql_error_text)" >&2
    exit 1
fi

# ---------------------------------------------------------------------------
# Operative grants, idempotency and convergence
# ---------------------------------------------------------------------------

printf '\n== Grants operativos, idempotencia y convergencia ==\n'

apply_grants || exit 1
printf 'grants operativos aplicados\n'

SNAPSHOT_FIRST="$(show_grants "$DB_USERNAME" "$DB_ACCOUNT_HOST")
$(show_grants "$DB_MIGRATIONS_USERNAME" "$DB_ACCOUNT_HOST")
$(show_grants "$DB_READONLY_USERNAME" "$DB_ACCOUNT_HOST")"

apply_grants || exit 1
SNAPSHOT_SECOND="$(show_grants "$DB_USERNAME" "$DB_ACCOUNT_HOST")
$(show_grants "$DB_MIGRATIONS_USERNAME" "$DB_ACCOUNT_HOST")
$(show_grants "$DB_READONLY_USERNAME" "$DB_ACCOUNT_HOST")"

if [ "$SNAPSHOT_FIRST" = "$SNAPSHOT_SECOND" ]; then
    report_pass "idempotencia: SHOW GRANTS idéntico entre dos corridas"
else
    report_fail "idempotencia: SHOW GRANTS difiere entre dos corridas" "diff: $(diff <(printf '%s\n' "$SNAPSHOT_FIRST") <(printf '%s\n' "$SNAPSHOT_SECOND") | head -n 10 | tr '\n' ' ')"
fi

# Excess injected on purpose between two runs.
sql_exec "$ADMIN_CNF" "" "GRANT UPDATE, DELETE ON \`$DB_DATABASE\`.\`audit_events\` TO $(account_literal "$DB_USERNAME" "$DB_ACCOUNT_HOST");"
excess_rc=$?
sql_exec "$ADMIN_CNF" "" "GRANT SELECT ON *.* TO $(account_literal "$DB_READONLY_USERNAME" "$DB_ACCOUNT_HOST");"
excess_rc=$((excess_rc + SQL_RC))
sql_exec "$ADMIN_CNF" "" "CREATE ROLE IF NOT EXISTS \`$PROBE_ROLE\`;"
sql_exec "$ADMIN_CNF" "" "GRANT \`$PROBE_ROLE\` TO $(account_literal "$DB_USERNAME" "$DB_ACCOUNT_HOST");"
excess_rc=$((excess_rc + SQL_RC))
CREATED_ROLES+=("$PROBE_ROLE")
if [ "$excess_rc" -ne 0 ]; then
    report_fail "inyección del exceso de prueba" "no se pudo preparar el exceso: $(sql_error_text)"
else
    report_pass "exceso inyectado: UPDATE/DELETE de app sobre audit_events, SELECT global y membresía de rol"
fi

apply_grants || exit 1
SNAPSHOT_THIRD="$(show_grants "$DB_USERNAME" "$DB_ACCOUNT_HOST")
$(show_grants "$DB_MIGRATIONS_USERNAME" "$DB_ACCOUNT_HOST")
$(show_grants "$DB_READONLY_USERNAME" "$DB_ACCOUNT_HOST")"

if [ "$SNAPSHOT_THIRD" = "$SNAPSHOT_FIRST" ]; then
    report_pass "convergencia: el exceso desaparece al re-correr los grants"
else
    report_fail "convergencia: quedan privilegios fuera de la matriz" "diff: $(diff <(printf '%s\n' "$SNAPSHOT_FIRST") <(printf '%s\n' "$SNAPSHOT_THIRD") | head -n 10 | tr '\n' ' ')"
fi

# ---------------------------------------------------------------------------
# information_schema assertions
# ---------------------------------------------------------------------------

printf '\n== information_schema ==\n'

coverage_assertions

# ---------------------------------------------------------------------------
# Probes with a real connection per account
# ---------------------------------------------------------------------------

printf '\n== Sondas de la cuenta de aplicación (%s) ==\n' "$DB_USERNAME"

probe_allowed "app: SELECT sobre la tabla de prueba" "$APP_CNF" "$DB_DATABASE" \
    "SELECT COUNT(*) FROM \`$PROBE_TABLE\`;"
probe_allowed "app: INSERT sobre la tabla de prueba" "$APP_CNF" "$DB_DATABASE" \
    "INSERT INTO \`$PROBE_TABLE\` (id, label) VALUES (1, 'probe');"
probe_allowed "app: UPDATE sobre la tabla de prueba" "$APP_CNF" "$DB_DATABASE" \
    "UPDATE \`$PROBE_TABLE\` SET label = 'updated' WHERE id = 1;"
probe_allowed "app: DELETE sobre la tabla de prueba" "$APP_CNF" "$DB_DATABASE" \
    "DELETE FROM \`$PROBE_TABLE\` WHERE id = 1;"
probe_allowed "app: INSERT sobre audit_events" "$APP_CNF" "$DB_DATABASE" \
    "INSERT INTO \`audit_events\` (event_uuid, occurred_at, actor_type, action) VALUES (UUID(), NOW(), 'system', 'database.user.grants.probe');"
probe_allowed "app: SELECT sobre audit_events" "$APP_CNF" "$DB_DATABASE" \
    "SELECT COUNT(*) FROM \`audit_events\`;"

probe_denied "app: UPDATE sobre audit_events denegado por privilegio" "$APP_CNF" "$DB_DATABASE" \
    "UPDATE \`audit_events\` SET action = 'database.user.grants.probe';" "1142"
probe_denied "app: DELETE sobre audit_events denegado por privilegio" "$APP_CNF" "$DB_DATABASE" \
    "DELETE FROM \`audit_events\`;" "1142"
probe_denied "app: CREATE TABLE denegado" "$APP_CNF" "$DB_DATABASE" \
    "CREATE TABLE \`$PROBE_TABLE_CREATED\` (id INT);" "1142"
probe_denied "app: ALTER TABLE denegado" "$APP_CNF" "$DB_DATABASE" \
    "ALTER TABLE \`$PROBE_TABLE\` ADD COLUMN extra INT;" "1142"
probe_denied "app: CREATE INDEX denegado" "$APP_CNF" "$DB_DATABASE" \
    "CREATE INDEX \`probe_index\` ON \`$PROBE_TABLE\` (label);" "1142"
probe_denied "app: CREATE TRIGGER denegado" "$APP_CNF" "$DB_DATABASE" \
    "CREATE TRIGGER \`probe_trigger\` BEFORE INSERT ON \`$PROBE_TABLE\` FOR EACH ROW SET NEW.label = 'x';" "1142"
probe_denied "app: CREATE DATABASE denegado" "$APP_CNF" "$DB_DATABASE" \
    "CREATE DATABASE \`${DB_DATABASE}_attempt\`;" "1044"
probe_denied "app: DROP DATABASE denegado" "$APP_CNF" "$DB_DATABASE" \
    "DROP DATABASE \`$OTHER_DATABASE\`;" "1044"
probe_denied "app: GRANT denegado" "$APP_CNF" "$DB_DATABASE" \
    "GRANT SELECT ON \`$DB_DATABASE\`.* TO $(account_literal "$DB_READONLY_USERNAME" "$DB_ACCOUNT_HOST");" "1044,1227,1142"

printf '\n== Sondas de la cuenta de solo lectura (%s) ==\n' "$DB_READONLY_USERNAME"

probe_allowed "readonly: SELECT sobre la tabla de prueba" "$READONLY_CNF" "$DB_DATABASE" \
    "SELECT COUNT(*) FROM \`$PROBE_TABLE\`;"
probe_allowed "readonly: SELECT sobre audit_events" "$READONLY_CNF" "$DB_DATABASE" \
    "SELECT COUNT(*) FROM \`audit_events\`;"
probe_denied "readonly: INSERT denegado" "$READONLY_CNF" "$DB_DATABASE" \
    "INSERT INTO \`$PROBE_TABLE\` (id, label) VALUES (2, 'probe');" "1142"
probe_denied "readonly: UPDATE denegado" "$READONLY_CNF" "$DB_DATABASE" \
    "UPDATE \`$PROBE_TABLE\` SET label = 'x';" "1142"
probe_denied "readonly: DELETE denegado" "$READONLY_CNF" "$DB_DATABASE" \
    "DELETE FROM \`$PROBE_TABLE\`;" "1142"
probe_denied "readonly: INSERT sobre audit_events denegado" "$READONLY_CNF" "$DB_DATABASE" \
    "INSERT INTO \`audit_events\` (event_uuid, occurred_at, actor_type, action) VALUES (UUID(), NOW(), 'system', 'database.user.grants.probe');" "1142"
probe_denied "readonly: UPDATE sobre audit_events denegado" "$READONLY_CNF" "$DB_DATABASE" \
    "UPDATE \`audit_events\` SET action = 'x';" "1142"
probe_denied "readonly: DELETE sobre audit_events denegado" "$READONLY_CNF" "$DB_DATABASE" \
    "DELETE FROM \`audit_events\`;" "1142"
probe_denied "readonly: CREATE TABLE denegado" "$READONLY_CNF" "$DB_DATABASE" \
    "CREATE TABLE \`$PROBE_TABLE_CREATED\` (id INT);" "1142"
probe_denied "readonly: ALTER TABLE denegado" "$READONLY_CNF" "$DB_DATABASE" \
    "ALTER TABLE \`$PROBE_TABLE\` ADD COLUMN extra INT;" "1142"
probe_denied "readonly: CREATE INDEX denegado" "$READONLY_CNF" "$DB_DATABASE" \
    "CREATE INDEX \`probe_index\` ON \`$PROBE_TABLE\` (label);" "1142"
probe_denied "readonly: CREATE TRIGGER denegado" "$READONLY_CNF" "$DB_DATABASE" \
    "CREATE TRIGGER \`probe_trigger\` BEFORE INSERT ON \`$PROBE_TABLE\` FOR EACH ROW SET NEW.label = 'x';" "1142"
probe_denied "readonly: CREATE DATABASE denegado" "$READONLY_CNF" "$DB_DATABASE" \
    "CREATE DATABASE \`${DB_DATABASE}_attempt\`;" "1044"
probe_denied "readonly: DROP DATABASE denegado" "$READONLY_CNF" "$DB_DATABASE" \
    "DROP DATABASE \`$OTHER_DATABASE\`;" "1044"
probe_denied "readonly: GRANT denegado" "$READONLY_CNF" "$DB_DATABASE" \
    "GRANT SELECT ON \`$DB_DATABASE\`.* TO $(account_literal "$DB_USERNAME" "$DB_ACCOUNT_HOST");" "1044,1227,1142"

printf '\n== Sondas de la cuenta de migraciones (%s) ==\n' "$DB_MIGRATIONS_USERNAME"

probe_allowed "migraciones: CREATE TABLE" "$MIGRATIONS_CNF" "$DB_DATABASE" \
    "CREATE TABLE \`$PROBE_TABLE_CREATED\` (id INT);"
probe_allowed "migraciones: ALTER TABLE" "$MIGRATIONS_CNF" "$DB_DATABASE" \
    "ALTER TABLE \`$PROBE_TABLE_CREATED\` ADD COLUMN label VARCHAR(32);"
probe_allowed "migraciones: CREATE INDEX" "$MIGRATIONS_CNF" "$DB_DATABASE" \
    "CREATE INDEX \`probe_index\` ON \`$PROBE_TABLE_CREATED\` (label);"
probe_allowed "migraciones: CREATE TRIGGER" "$MIGRATIONS_CNF" "$DB_DATABASE" \
    "CREATE TRIGGER \`probe_trigger\` BEFORE INSERT ON \`$PROBE_TABLE_CREATED\` FOR EACH ROW SET NEW.label = 'x';"
probe_allowed "migraciones: DROP TRIGGER" "$MIGRATIONS_CNF" "$DB_DATABASE" \
    "DROP TRIGGER \`probe_trigger\`;"
probe_allowed "migraciones: INSERT" "$MIGRATIONS_CNF" "$DB_DATABASE" \
    "INSERT INTO \`$PROBE_TABLE\` (id, label) VALUES (3, 'probe');"
probe_allowed "migraciones: UPDATE" "$MIGRATIONS_CNF" "$DB_DATABASE" \
    "UPDATE \`$PROBE_TABLE\` SET label = 'updated' WHERE id = 3;"
probe_allowed "migraciones: DELETE" "$MIGRATIONS_CNF" "$DB_DATABASE" \
    "DELETE FROM \`$PROBE_TABLE\` WHERE id = 3;"
probe_allowed "migraciones: INSERT sobre audit_events" "$MIGRATIONS_CNF" "$DB_DATABASE" \
    "INSERT INTO \`audit_events\` (event_uuid, occurred_at, actor_type, action) VALUES (UUID(), NOW(), 'system', 'database.user.grants.probe');"
probe_allowed "migraciones: SELECT sobre audit_events" "$MIGRATIONS_CNF" "$DB_DATABASE" \
    "SELECT COUNT(*) FROM \`audit_events\`;"
probe_granted_or_stopped_by_trigger "migraciones: UPDATE sobre audit_events no es rechazado por privilegios" "$MIGRATIONS_CNF" "$DB_DATABASE" \
    "UPDATE \`audit_events\` SET action = 'database.user.grants.probe';"
probe_granted_or_stopped_by_trigger "migraciones: DELETE sobre audit_events no es rechazado por privilegios" "$MIGRATIONS_CNF" "$DB_DATABASE" \
    "DELETE FROM \`audit_events\`;"
probe_denied "migraciones: CREATE DATABASE denegado" "$MIGRATIONS_CNF" "$DB_DATABASE" \
    "CREATE DATABASE \`${DB_DATABASE}_attempt\`;" "1044"
probe_denied "migraciones: DROP DATABASE denegado" "$MIGRATIONS_CNF" "$DB_DATABASE" \
    "DROP DATABASE \`$OTHER_DATABASE\`;" "1044"
probe_denied "migraciones: GRANT denegado" "$MIGRATIONS_CNF" "$DB_DATABASE" \
    "GRANT SELECT ON \`$DB_DATABASE\`.* TO $(account_literal "$DB_READONLY_USERNAME" "$DB_ACCOUNT_HOST");" "1044,1227,1142"
probe_denied "migraciones: CREATE USER denegado" "$MIGRATIONS_CNF" "$DB_DATABASE" \
    "CREATE USER $(account_literal "${DB_USERNAME}_attempt" "$DB_ACCOUNT_HOST") IDENTIFIED BY RANDOM PASSWORD;" "1044,1227,1142"
probe_denied "migraciones: CREATE PROCEDURE denegado" "$MIGRATIONS_CNF" "$DB_DATABASE" \
    "CREATE PROCEDURE \`database_user_grants_probe_routine\` () SELECT 1;" "1044,1142"
probe_denied "migraciones: CREATE EVENT denegado" "$MIGRATIONS_CNF" "$DB_DATABASE" \
    "CREATE EVENT \`database_user_grants_probe_event\` ON SCHEDULE EVERY 1 DAY DO SELECT 1;" "1044,1142,1227"

# ---------------------------------------------------------------------------
# Recovery: a table created after the last grants run has no table level grants
# ---------------------------------------------------------------------------

printf '\n== Recuperación: tabla creada después de la última corrida de grants ==\n'

RECOVERY_TABLE="${PROBE_TABLE_CREATED}_after_grants"
sql_exec "$MIGRATIONS_CNF" "$DB_DATABASE" "CREATE TABLE \`$RECOVERY_TABLE\` (id INT PRIMARY KEY, label VARCHAR(32) NOT NULL);"
if [ "$SQL_RC" -ne 0 ]; then
    report_fail "recuperación: la cuenta de migraciones crea una tabla nueva" "rc=$SQL_RC $(sql_error_text)"
else
    report_pass "recuperación: la cuenta de migraciones crea una tabla nueva"

    probe_allowed "recuperación: app con INSERT en la tabla nueva" "$APP_CNF" "$DB_DATABASE" \
        "INSERT INTO \`$RECOVERY_TABLE\` (id, label) VALUES (1, 'probe');"
    probe_denied "recuperación: app sin UPDATE en la tabla nueva" "$APP_CNF" "$DB_DATABASE" \
        "UPDATE \`$RECOVERY_TABLE\` SET label = 'updated' WHERE id = 1;" "1142"
    probe_denied "recuperación: app sin DELETE en la tabla nueva" "$APP_CNF" "$DB_DATABASE" \
        "DELETE FROM \`$RECOVERY_TABLE\` WHERE id = 1;" "1142"
    probe_denied "recuperación: migraciones sin DROP en la tabla nueva" "$MIGRATIONS_CNF" "$DB_DATABASE" \
        "DROP TABLE \`$RECOVERY_TABLE\`;" "1142"

    coverage_output="$("$SELF" --check-grant-coverage 2>&1)"
    coverage_rc=$?
    if [ "$coverage_rc" -ne 0 ] &&
        printf '%s' "$coverage_output" | grep -q 'la cuenta de aplicación tiene UPDATE y DELETE en todas las demás tablas' &&
        printf '%s' "$coverage_output" | grep -q 'la cuenta de migraciones tiene DROP de tabla en todas las tablas de la base'; then
        report_pass "recuperación: una tabla sin grants hace fallar el gate (salida $coverage_rc)"
    else
        report_fail "recuperación: una tabla sin grants debería hacer fallar el gate" \
            "salida $coverage_rc: $(printf '%s' "$coverage_output" | tail -n 5 | tr '\n' ' ')"
    fi

    apply_grants || exit 1
    printf 'grants re-aplicados después de crear la tabla\n'

    probe_allowed "recuperación: app con UPDATE en la tabla nueva" "$APP_CNF" "$DB_DATABASE" \
        "UPDATE \`$RECOVERY_TABLE\` SET label = 'updated' WHERE id = 1;"
    probe_allowed "recuperación: app con DELETE en la tabla nueva" "$APP_CNF" "$DB_DATABASE" \
        "DELETE FROM \`$RECOVERY_TABLE\` WHERE id = 1;"
    probe_allowed "recuperación: migraciones con DROP en la tabla nueva" "$MIGRATIONS_CNF" "$DB_DATABASE" \
        "DROP TABLE \`$RECOVERY_TABLE\`;"

    coverage_output="$("$SELF" --check-grant-coverage 2>&1)"
    coverage_rc=$?
    if [ "$coverage_rc" -eq 0 ]; then
        report_pass "recuperación: el gate vuelve a pasar después de re-correr los grants"
    else
        report_fail "recuperación: el gate sigue fallando después de re-correr los grants" \
            "salida $coverage_rc: $(printf '%s' "$coverage_output" | tail -n 5 | tr '\n' ' ')"
    fi
fi

# ---------------------------------------------------------------------------
# Retention preservation
# ---------------------------------------------------------------------------

printf '\n== Preservación de la retención (%s) ==\n' "$DB_RETENTION_USERNAME"

RETENTION_SNAPSHOT_AFTER="$(show_grants "$DB_RETENTION_USERNAME" "$DB_ACCOUNT_HOST")"
if [ "$RETENTION_SNAPSHOT_BEFORE" = "$RETENTION_SNAPSHOT_AFTER" ]; then
    report_pass "retención: grants idénticos antes y después"
else
    report_fail "retención: los grants cambiaron" "antes: $RETENTION_SNAPSHOT_BEFORE / después: $RETENTION_SNAPSHOT_AFTER"
fi

probe_denied "retención: UPDATE sobre audit_events denegado" "$RETENTION_CNF" "$DB_DATABASE" \
    "UPDATE \`audit_events\` SET action = 'x';" "1142,1044"

# ---------------------------------------------------------------------------
# Fail-closed probes
# ---------------------------------------------------------------------------

printf '\n== Fail-closed ==\n'

# Baseline taken here on purpose: the recovery block re-applies the grants, so
# the snapshot of an earlier step is no longer the state under test.
FAIL_CLOSED_SNAPSHOT_BEFORE="$(show_grants "$DB_USERNAME" "$DB_ACCOUNT_HOST")
$(show_grants "$DB_MIGRATIONS_USERNAME" "$DB_ACCOUNT_HOST")
$(show_grants "$DB_READONLY_USERNAME" "$DB_ACCOUNT_HOST")"

for name in "${REQUIRED_VARS[@]}"; do
    for mode in absent empty; do
        if [ "$mode" = "empty" ] && is_empty_allowed "$name"; then
            continue
        fi
        if [ "$mode" = "absent" ]; then
            output="$(env -u "$name" "$SELF" --apply-grants 2>&1)"
        else
            output="$(env "$name=" "$SELF" --apply-grants 2>&1)"
        fi
        rc=$?
        if [ "$rc" -eq 0 ]; then
            report_fail "fail-closed ($name $mode)" "el wrapper terminó con éxito"
        elif ! printf '%s' "$output" | grep -q "$name"; then
            report_fail "fail-closed ($name $mode)" "el mensaje no nombra la variable: $output"
        elif printf '%s' "$output" | grep -q '^server:'; then
            report_fail "fail-closed ($name $mode)" "el wrapper se conectó antes de abortar"
        else
            report_pass "fail-closed ($name $mode): aborta sin conectarse"
        fi
    done
done

FAIL_CLOSED_SNAPSHOT_AFTER="$(show_grants "$DB_USERNAME" "$DB_ACCOUNT_HOST")
$(show_grants "$DB_MIGRATIONS_USERNAME" "$DB_ACCOUNT_HOST")
$(show_grants "$DB_READONLY_USERNAME" "$DB_ACCOUNT_HOST")"
if [ "$FAIL_CLOSED_SNAPSHOT_BEFORE" = "$FAIL_CLOSED_SNAPSHOT_AFTER" ]; then
    report_pass "fail-closed: los grants quedan idénticos al snapshot previo"
else
    report_fail "fail-closed: los grants cambiaron" "diff: $(diff <(printf '%s\n' "$FAIL_CLOSED_SNAPSHOT_BEFORE") <(printf '%s\n' "$FAIL_CLOSED_SNAPSHOT_AFTER") | head -n 10 | tr '\n' ' ')"
fi

# ---------------------------------------------------------------------------
# Target guards of --apply-grants
# ---------------------------------------------------------------------------

printf '\n== Guardas de destino de --apply-grants ==\n'

output="$(env -u DB_GRANTS_CONFIRM_DATABASE "$SELF" --apply-grants 2>&1)"
rc=$?
if [ "$rc" -ne 0 ] && printf '%s' "$output" | grep -q 'DB_GRANTS_CONFIRM_DATABASE' && ! printf '%s' "$output" | grep -q '^server:'; then
    report_pass "guarda de destino (DB_GRANTS_CONFIRM_DATABASE ausente): aborta sin conectarse"
else
    report_fail "guarda de destino (DB_GRANTS_CONFIRM_DATABASE ausente)" "rc=$rc: $output"
fi

output="$(env DB_GRANTS_CONFIRM_DATABASE="${DB_DATABASE}_otra" "$SELF" --apply-grants 2>&1)"
rc=$?
if [ "$rc" -ne 0 ] && printf '%s' "$output" | grep -q 'DB_GRANTS_CONFIRM_DATABASE' && ! printf '%s' "$output" | grep -q '^server:'; then
    report_pass "guarda de destino (base confirmada distinta): aborta sin conectarse"
else
    report_fail "guarda de destino (base confirmada distinta)" "rc=$rc: $output"
fi

output="$(env -u DB_GRANTS_ALLOW_NON_LOCAL_HOST DB_HOST=db.example.invalid "$SELF" --apply-grants 2>&1)"
rc=$?
if [ "$rc" -ne 0 ] && printf '%s' "$output" | grep -q 'DB_GRANTS_ALLOW_NON_LOCAL_HOST' && ! printf '%s' "$output" | grep -q '^server:'; then
    report_pass "guarda de entorno (host no local sin DB_GRANTS_ALLOW_NON_LOCAL_HOST): aborta sin conectarse"
else
    report_fail "guarda de entorno (host no local sin DB_GRANTS_ALLOW_NON_LOCAL_HOST)" "rc=$rc: $output"
fi

output="$(env -u DB_GRANTS_ROTATE_EXISTING_PASSWORDS "$SELF" --apply-grants 2>&1)"
rc=$?
if [ "$rc" -ne 0 ] && printf '%s' "$output" | grep -q 'DB_GRANTS_ROTATE_EXISTING_PASSWORDS'; then
    report_pass "guarda de rotación (cuentas existentes sin DB_GRANTS_ROTATE_EXISTING_PASSWORDS): aborta sin cambiar grants"
else
    report_fail "guarda de rotación (cuentas existentes sin DB_GRANTS_ROTATE_EXISTING_PASSWORDS)" "rc=$rc: $output"
fi

GUARD_SNAPSHOT_AFTER="$(show_grants "$DB_USERNAME" "$DB_ACCOUNT_HOST")
$(show_grants "$DB_MIGRATIONS_USERNAME" "$DB_ACCOUNT_HOST")
$(show_grants "$DB_READONLY_USERNAME" "$DB_ACCOUNT_HOST")"
if [ "$FAIL_CLOSED_SNAPSHOT_BEFORE" = "$GUARD_SNAPSHOT_AFTER" ]; then
    report_pass "guardas de destino: los grants quedan idénticos al snapshot previo"
else
    report_fail "guardas de destino: los grants cambiaron" "diff: $(diff <(printf '%s\n' "$FAIL_CLOSED_SNAPSHOT_BEFORE") <(printf '%s\n' "$GUARD_SNAPSHOT_AFTER") | head -n 10 | tr '\n' ' ')"
fi

# ---------------------------------------------------------------------------
# Destructive-if-allowed probes (last, so nothing else depends on the objects)
# ---------------------------------------------------------------------------

printf '\n== Sondas destructivas (últimas) ==\n'

probe_denied "app: DROP TABLE sobre la tabla de prueba denegado" "$APP_CNF" "$DB_DATABASE" \
    "DROP TABLE \`$PROBE_TABLE\`;" "1142"
probe_denied "app: DROP TABLE sobre audit_events denegado" "$APP_CNF" "$DB_DATABASE" \
    "DROP TABLE \`audit_events\`;" "1142"
probe_denied "app: DROP TRIGGER denegado" "$APP_CNF" "$DB_DATABASE" \
    "DROP TRIGGER \`$AUDIT_UPDATE_TRIGGER\`;" "1142"
probe_denied "readonly: DROP TABLE denegado" "$READONLY_CNF" "$DB_DATABASE" \
    "DROP TABLE \`$PROBE_TABLE\`;" "1142"
probe_allowed "migraciones: DROP TABLE sobre una tabla con grant" "$MIGRATIONS_CNF" "$DB_DATABASE" \
    "DROP TABLE \`$PROBE_TABLE\`;"
probe_denied "migraciones: DROP DATABASE sobre la base destino denegado" "$MIGRATIONS_CNF" "$DB_DATABASE" \
    "DROP DATABASE \`$DB_DATABASE\`;" "1044"

# ---------------------------------------------------------------------------
# Application continuity with the current application role
# ---------------------------------------------------------------------------

printf '\n== Continuidad de la aplicación ==\n'

continuity_output="$(
    cd "$BACKEND_DIR" &&
        env -u DB_USERNAME -u DB_PASSWORD -u DB_MIGRATIONS_USERNAME -u DB_MIGRATIONS_PASSWORD \
            -u DB_READONLY_USERNAME -u DB_READONLY_PASSWORD \
            -u DB_RETENTION_USERNAME -u DB_RETENTION_PASSWORD \
            DB_CONNECTION=mysql DB_HOST="$DB_HOST" DB_PORT="$DB_PORT" DB_DATABASE="$CONTINUITY_DATABASE" \
            php vendor/bin/phpunit "$CONTINUITY_TEST" 2>&1
)"
continuity_rc=$?
if [ "$continuity_rc" -eq 0 ]; then
    report_pass "continuidad: $CONTINUITY_TEST en verde con la cuenta vigente de la aplicación"
else
    report_fail "continuidad: $CONTINUITY_TEST falló con la cuenta vigente de la aplicación" \
        "$(printf '%s' "$continuity_output" | tail -n 20 | tr '\n' ' ')"
fi

# ---------------------------------------------------------------------------
# Cleanup and final assertions
# ---------------------------------------------------------------------------

printf '\n== Limpieza ==\n'

for role in "${CREATED_ROLES[@]:-}"; do
    [ -n "$role" ] || continue
    sql_exec "$ADMIN_CNF" "" "DROP ROLE IF EXISTS \`$role\`;"
done
CREATED_ROLES=()

for db in "${CREATED_DATABASES[@]:-}"; do
    [ -n "$db" ] || continue
    sql_exec "$ADMIN_CNF" "" "DROP DATABASE IF EXISTS \`$db\`;"
done
CREATED_DATABASES=()

for account in "${CREATED_ACCOUNTS[@]:-}"; do
    [ -n "$account" ] || continue
    sql_exec "$ADMIN_CNF" "" "DROP USER IF EXISTS $account;"
done
CREATED_ACCOUNTS=()

sql_exec "$ADMIN_CNF" "" "SELECT COUNT(*) FROM information_schema.schemata WHERE schema_name IN ('$(sql_escape "$DB_DATABASE")', '$(sql_escape "$OTHER_DATABASE")', '$(sql_escape "$CONTINUITY_DATABASE")');"
if [ "${SQL_STDOUT//[$'\t\r\n ']/}" = "0" ]; then
    report_pass "limpieza: las bases desechables ya no existen"
else
    report_fail "limpieza: quedan bases desechables" "observado: $SQL_STDOUT"
fi

leftover_accounts=0
while read -r user host; do
    if account_exists "$user" "$host"; then
        leftover_accounts=$((leftover_accounts + 1))
    fi
done < <(managed_accounts)
if [ "$leftover_accounts" -eq 0 ]; then
    report_pass "limpieza: las cuentas gestionadas creadas por el harness ya no existen"
else
    report_fail "limpieza: quedan cuentas gestionadas" "observado: $leftover_accounts"
fi

rm -rf "$scratch"
if [ -d "$scratch" ]; then
    report_fail "limpieza: quedan temporales del harness" "$scratch"
else
    report_pass "limpieza: no quedan temporales del harness"
fi

printf '\n== Resumen ==\n'
printf 'sondas en verde: %d\n' "$PROBES_PASSED"
printf 'sondas en rojo: %d\n' "$PROBES_FAILED"
if [ "${#NOTES[@]}" -gt 0 ]; then
    printf 'observaciones:\n'
    for note in "${NOTES[@]}"; do
        printf '  - %s\n' "$note"
    done
fi

if [ "$PROBES_FAILED" -ne 0 ]; then
    exit 1
fi
exit 0
