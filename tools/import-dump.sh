#!/usr/bin/env bash
#
# Import a SQL dump into the current database of this wp-docker project.
#
# - Uses the running db service from compose.yml (starts it if needed)
# - Backs up the current database before replacing it (unless --no-backup)
# - Supports plain .sql and gzipped .sql.gz dumps
# - Recreates the target database from DB_NAME in .env, then imports the dump
# - Automatically restores the backup if the import fails
#
# Usage:
#   ./tools/import-dump.sh [options] <dump-file>
#
# Options:
#   -y, --yes          Do not ask for confirmation (required for non-interactive use)
#       --no-backup    Skip backing up the current database
#       --save-initial Save the dump to config/db/init/initial.sql(.gz) so that
#                      future fresh starts import it automatically
#   -h, --help         Show this help

set -Eeuo pipefail
umask 077

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
ROOT_DIR="$(cd "$SCRIPT_DIR/.." && pwd)"
COMPOSE_FILE="$ROOT_DIR/compose.yml"
ENV_FILE="$ROOT_DIR/.env"
BACKUP_DIR="$ROOT_DIR/backups"
INIT_DIR="$ROOT_DIR/config/db/init"

RED='\033[0;31m'
GREEN='\033[0;32m'
YELLOW='\033[1;33m'
BLUE='\033[0;34m'
NC='\033[0m'

die() {
    echo -e "${RED}Error: $*${NC}" >&2
    exit 1
}

info() {
    echo -e "${BLUE}$*${NC}"
}

success() {
    echo -e "${GREEN}$*${NC}"
}

warn() {
    echo -e "${YELLOW}$*${NC}"
}

usage() {
    awk 'NR > 1 && /^#/ { sub(/^# ?/, ""); print; next } NR > 1 { exit }' "${BASH_SOURCE[0]}"
}

AUTO_YES=false
DO_BACKUP=true
SAVE_INITIAL=false
DUMP_FILE=""

while [[ $# -gt 0 ]]; do
    case "$1" in
        -y|--yes)
            AUTO_YES=true
            shift
            ;;
        --no-backup)
            DO_BACKUP=false
            shift
            ;;
        --save-initial)
            SAVE_INITIAL=true
            shift
            ;;
        -h|--help)
            usage
            exit 0
            ;;
        --)
            shift
            break
            ;;
        -*)
            die "Unknown option: $1 (use --help)"
            ;;
        *)
            if [[ -n "$DUMP_FILE" ]]; then
                die "Only one dump file may be specified."
            fi
            DUMP_FILE="$1"
            shift
            ;;
    esac
done

if [[ $# -gt 0 ]]; then
    if [[ -n "$DUMP_FILE" ]]; then
        die "Only one dump file may be specified."
    fi
    DUMP_FILE="$1"
fi

if [[ -z "$DUMP_FILE" ]]; then
    usage >&2
    exit 1
fi

if [[ ! -f "$DUMP_FILE" || ! -r "$DUMP_FILE" ]]; then
    die "Dump file is not readable: $DUMP_FILE"
fi
if [[ ! -s "$DUMP_FILE" ]]; then
    die "Dump file is empty: $DUMP_FILE"
fi

# Resolve a possibly relative dump path to an absolute path before changing anything.
DUMP_DIR="$(cd "$(dirname "$DUMP_FILE")" && pwd)"
DUMP_FILE="$DUMP_DIR/$(basename "$DUMP_FILE")"

# Load project configuration the same way start.sh does.
if [[ -f "$ENV_FILE" ]]; then
    set -a
    # shellcheck disable=SC1090
    source "$ENV_FILE"
    set +a
fi

DB_NAME="${DB_NAME:-wordpress}"
DB_USER="${DB_USER:-username}"
DB_ROOT_PASSWORD="${DB_ROOT_PASSWORD:-root}"
TABLE_PREFIX="${TABLE_PREFIX:-wp_}"
PROJECT_NAME="${PROJECT_NAME:-app}"

if [[ -z "$DB_NAME" ]]; then
    die "DB_NAME is empty. Check .env."
fi
if [[ ! "$DB_NAME" =~ ^[A-Za-z0-9_-]+$ ]]; then
    die "Unsupported DB_NAME '$DB_NAME'. Use only letters, digits, '_' and '-'."
fi
if ! [[ "$TABLE_PREFIX" =~ ^[A-Za-z0-9_]+$ ]]; then
    TABLE_PREFIX=""
fi

command -v docker >/dev/null 2>&1 || die "Docker is not installed or not in PATH."
docker compose version >/dev/null 2>&1 || die "Docker Compose is not available."
[[ -f "$COMPOSE_FILE" ]] || die "compose.yml not found next to this script."

COMPOSE=(docker compose -f "$COMPOSE_FILE")

# Detect gzip by magic bytes (1f 8b) instead of trusting only the extension.
GZIPPED=false
MAGIC="$(LC_ALL=C head -c 2 "$DUMP_FILE" | od -An -tx1 | tr -d ' \n')"
if [[ "$MAGIC" == "1f8b" ]]; then
    GZIPPED=true
fi

if [[ "$GZIPPED" == true ]]; then
    command -v gzip >/dev/null 2>&1 || die "gzip is required to read this dump."
    gzip -t "$DUMP_FILE" 2>/dev/null || die "Dump file is not a valid gzip file: $DUMP_FILE"
else
    # Catch accidentally passing a .gz file whose bytes are broken.
    case "$DUMP_FILE" in
        *.gz|*.gzip)
            die "File has a .gz extension but is not valid gzip: $DUMP_FILE"
            ;;
    esac
fi

db_mysql() {
    "${COMPOSE[@]}" exec -T -e MYSQL_PWD="$DB_ROOT_PASSWORD" db \
        mysql --default-character-set=utf8mb4 -u root "$@"
}

db_mysqldump() {
    "${COMPOSE[@]}" exec -T -e MYSQL_PWD="$DB_ROOT_PASSWORD" db \
        mysqldump --default-character-set=utf8mb4 -u root "$@"
}

echo -e "${BLUE}Using configuration from ${ENV_FILE}${NC}"
if [[ ! -f "$ENV_FILE" ]]; then
    warn "No .env file found; using defaults from compose.yml."
fi
echo "  Project:   $PROJECT_NAME"
echo "  Database:  $DB_NAME"
echo "  Dump file: $DUMP_FILE ($([[ "$GZIPPED" == true ]] && echo "gzip" || echo "plain SQL"))"
echo ""

# Ensure the db service exists and is running.
db_running="$("${COMPOSE[@]}" ps --status running --services 2>/dev/null | grep -x 'db' || true)"
if [[ -z "$db_running" ]]; then
    info "Starting database container..."
    "${COMPOSE[@]}" up -d db
fi

info "Waiting for MySQL to be ready..."
ready=false
for _ in $(seq 1 60); do
    if "${COMPOSE[@]}" exec -T -e MYSQL_PWD="$DB_ROOT_PASSWORD" db \
        mysql -u root -e "SELECT 1" >/dev/null 2>&1; then
        ready=true
        break
    fi
    sleep 1
done
if [[ "$ready" != true ]]; then
    die "MySQL did not become ready within 60 seconds. Check: ${COMPOSE[*]} logs db"
fi

db_exists="$(db_mysql -N -B -e "SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = '$DB_NAME'" 2>/dev/null | tr -d '[:space:]')"
existing_tables=0
if [[ "$db_exists" == "1" ]]; then
    existing_tables="$(db_mysql -N -B -e "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = '$DB_NAME'" 2>/dev/null | tr -d '[:space:]')"
fi

if [[ "$existing_tables" != "0" && "$AUTO_YES" != true ]]; then
    if [[ ! -t 0 ]]; then
        die "Database '$DB_NAME' has $existing_tables table(s). Re-run with --yes in non-interactive mode."
    fi
    warn "Database '$DB_NAME' currently has $existing_tables table(s) and will be replaced."
    read -r -p "Continue? (y/N): " answer
    if [[ ! "$answer" =~ ^[Yy]$ ]]; then
        echo "Cancelled."
        exit 0
    fi
fi

BACKUP_FILE=""
if [[ "$DO_BACKUP" == true && "$db_exists" == "1" ]]; then
    mkdir -p "$BACKUP_DIR"
    BACKUP_FILE="$BACKUP_DIR/pre-import-${DB_NAME}-$(date +%Y%m%d-%H%M%S).sql.gz"
    info "Backing up current database to $BACKUP_FILE ..."
    if ! db_mysqldump --single-transaction --quick --routines --triggers --events \
        --no-tablespaces "$DB_NAME" | gzip -c > "$BACKUP_FILE"; then
        rm -f "$BACKUP_FILE"
        die "Failed to back up the current database. Aborting before making changes."
    fi
    if [[ ! -s "$BACKUP_FILE" ]] || ! gzip -t "$BACKUP_FILE" 2>/dev/null; then
        rm -f "$BACKUP_FILE"
        die "Backup file is empty or invalid. Aborting before making changes."
    fi
    success "Backup created: $BACKUP_FILE"
    echo ""
fi

recreate_database() {
    db_mysql -e "DROP DATABASE IF EXISTS \`$DB_NAME\`; CREATE DATABASE \`$DB_NAME\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
    # Re-apply the WordPress user's grant in case DB_NAME changed or the DB was recreated.
    if [[ "$DB_USER" =~ ^[A-Za-z0-9_.-]+$ ]]; then
        db_mysql -e "GRANT ALL PRIVILEGES ON \`$DB_NAME\`.* TO '$DB_USER'@'%'; FLUSH PRIVILEGES;" >/dev/null 2>&1 || true
    fi
}

import_dump() {
    if [[ "$GZIPPED" == true ]]; then
        gzip -dc "$DUMP_FILE" | db_mysql "$DB_NAME"
    else
        db_mysql "$DB_NAME" < "$DUMP_FILE"
    fi
}

restore_backup() {
    [[ -n "$BACKUP_FILE" && -s "$BACKUP_FILE" ]] || return 0
    warn "Restoring previous database from backup..."
    if recreate_database && { gzip -dc "$BACKUP_FILE" | db_mysql "$DB_NAME"; }; then
        success "Previous database restored from $BACKUP_FILE"
    else
        warn "Automatic restore failed. Restore manually with:"
        echo "  ./tools/import-dump.sh \"$BACKUP_FILE\" --yes --no-backup"
    fi
}

info "Recreating database '$DB_NAME'..."
if ! recreate_database; then
    die "Could not recreate database '$DB_NAME'."
fi

info "Importing dump..."
if ! import_dump; then
    echo ""
    warn "Import failed."
    restore_backup
    exit 1
fi

table_count="$(db_mysql -N -B -e "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = '$DB_NAME' AND TABLE_TYPE = 'BASE TABLE'" | tr -d '[:space:]')"
view_count="$(db_mysql -N -B -e "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = '$DB_NAME' AND TABLE_TYPE = 'VIEW'" | tr -d '[:space:]')"

echo ""
success "Import completed into database '$DB_NAME'."
echo "  Tables: $table_count"
echo "  Views:  $view_count"
if [[ -n "$BACKUP_FILE" ]]; then
    echo "  Backup: $BACKUP_FILE"
fi

if [[ "$SAVE_INITIAL" == true ]]; then
    if [[ ! -d "$INIT_DIR" ]]; then
        mkdir -p "$INIT_DIR"
    fi
    rm -f "$INIT_DIR/initial.sql" "$INIT_DIR/initial.sql.gz"
    if [[ "$GZIPPED" == true ]]; then
        INITIAL_FILE="$INIT_DIR/initial.sql.gz"
    else
        INITIAL_FILE="$INIT_DIR/initial.sql"
    fi
    cp "$DUMP_FILE" "$INITIAL_FILE"
    chmod 600 "$INITIAL_FILE"
    success "Saved as initial database dump: $INITIAL_FILE"
    echo "  Fresh starts (./start.sh --fresh) will import it automatically."
fi

if [[ -n "$TABLE_PREFIX" ]]; then
    site_url="$(db_mysql -N -B "$DB_NAME" -e "SELECT option_value FROM \`${TABLE_PREFIX}options\` WHERE option_name = 'siteurl' LIMIT 1" 2>/dev/null || true)"
    home_url="$(db_mysql -N -B "$DB_NAME" -e "SELECT option_value FROM \`${TABLE_PREFIX}options\` WHERE option_name = 'home' LIMIT 1" 2>/dev/null || true)"
    if [[ -n "$site_url" || -n "$home_url" ]]; then
        echo ""
        echo "Imported WordPress URLs:"
        echo "  siteurl: ${site_url:-<not set>}"
        echo "  home:    ${home_url:-<not set>}"
        echo ""
        warn "If these are production URLs, update siteurl/home (and serialized data) for local use."
    fi
fi
