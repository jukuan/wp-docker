#!/bin/bash
set -o pipefail

# Always operate from the repository root so compose/.env paths are stable.
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
cd "$SCRIPT_DIR" || exit 1

# Colors for output
RED='\033[0;31m'
GREEN='\033[0;32m'
YELLOW='\033[1;33m'
BLUE='\033[0;34m'
NC='\033[0m' # No Color

random_password() {
    if command -v openssl >/dev/null 2>&1; then
        openssl rand -base64 24 | tr -dc 'A-Za-z0-9' | head -c 20
    else
        LC_ALL=C tr -dc 'A-Za-z0-9' < /dev/urandom | head -c 20
    fi
}

db_data_exists() {
    [ -d dbData ] && [ -n "$(find dbData -mindepth 1 ! -name .gitignore -print -quit 2>/dev/null)" ]
}

clean_db_data() {
    mkdir -p dbData
    find dbData -mindepth 1 ! -name .gitignore -exec rm -rf {} + 2>/dev/null || true
}

write_env_file() {
    local db_name="${1:-wordpress}"
    local db_user="${2:-wpuser}"
    local db_password="${3:-}"
    local db_root_password="${4:-}"
    local table_prefix="${5:-wp_}"

    if [ -z "$db_password" ]; then db_password="$(random_password)"; fi
    if [ -z "$db_root_password" ]; then db_root_password="$(random_password)"; fi

    umask 077
    cat > .env << EOF
# Project Configuration
PROJECT_NAME=${PROJECT_NAME:-app}
IP=${IP:-127.0.0.1}

# Ports
NGINX_PORT=${NGINX_PORT:-9000}
PMA_PORT=${PMA_PORT:-8082}
DB_PORT=${DB_PORT:-3306}

# Database Configuration
DB_NAME=${db_name}
DB_USER=${db_user}
DB_PASSWORD=${db_password}
DB_ROOT_PASSWORD=${db_root_password}
TABLE_PREFIX=${table_prefix}

# WordPress Configuration
WP_PROJECT_DIR=${WP_PROJECT_DIR:-./public_html}
WP_DEBUG=${WP_DEBUG:-false}
WP_DEBUG_LOG=${WP_DEBUG_LOG:-false}
WP_DEBUG_DISPLAY=${WP_DEBUG_DISPLAY:-false}
# Optional: force local URL when imported DB still has production URLs
WP_HOME=
WP_SITEURL=
EOF
    chmod 600 .env
}

prompt_edit_env() {
    if [ ! -t 0 ]; then
        return 0
    fi
    local reply
    read -r -p "Do you want to edit .env now? (y/N): " -n 1 reply
    echo
    if [[ "$reply" =~ ^[Yy]$ ]]; then
        ${EDITOR:-nano} .env
    fi
}

generate_env_file() {
    if [ -f .env ]; then
        echo -e "${GREEN}✓ Using existing .env file${NC}"
        return 0
    fi

    echo -e "${YELLOW}📝 .env file not found. Generating default configuration...${NC}"
    write_env_file
    echo -e "${GREEN}✓ .env file created with secure random passwords${NC}"
    echo -e "${BLUE}📋 Database credentials saved in .env file${NC}"
    echo -e "${YELLOW}⚠️  Please review and adjust .env file if needed${NC}"
    echo ""
    prompt_edit_env
}

load_env() {
    generate_env_file
    set -a
    # shellcheck disable=SC1091
    source .env
    set +a
    echo -e "${GREEN}✓ Loaded configuration from .env file${NC}"
}

validate_env() {
    local missing_vars=()

    if [ -z "${DB_NAME:-}" ]; then missing_vars+=("DB_NAME"); fi
    if [ -z "${DB_USER:-}" ]; then missing_vars+=("DB_USER"); fi
    if [ -z "${DB_PASSWORD:-}" ]; then missing_vars+=("DB_PASSWORD"); fi
    if [ -z "${DB_ROOT_PASSWORD:-}" ]; then missing_vars+=("DB_ROOT_PASSWORD"); fi

    if [ ${#missing_vars[@]} -ne 0 ]; then
        echo -e "${RED}❌ Missing required environment variables: ${missing_vars[*]}${NC}"
        echo -e "${YELLOW}Please add them to .env file${NC}"
        exit 1
    fi

    for port_var in NGINX_PORT PMA_PORT DB_PORT; do
        local port="${!port_var:-}"
        if [ -n "$port" ] && ! [[ "$port" =~ ^[0-9]+$ ]]; then
            echo -e "${RED}❌ $port_var must be a number, got: $port${NC}"
            exit 1
        fi
    done
}

# Apply sane fallbacks from .env/current shell.
apply_defaults() {
    PROJECT_NAME=${PROJECT_NAME:-app}
    IP=${IP:-127.0.0.1}
    NGINX_PORT=${NGINX_PORT:-9000}
    PMA_PORT=${PMA_PORT:-8082}
    DB_PORT=${DB_PORT:-3306}
    DB_NAME=${DB_NAME:-wordpress}
    DB_USER=${DB_USER:-wpuser}
    TABLE_PREFIX=${TABLE_PREFIX:-wp_}
    WP_PROJECT_DIR=${WP_PROJECT_DIR:-./public_html}
}

require_docker() {
    if ! command -v docker >/dev/null 2>&1; then
        echo -e "${RED}❌ Docker is not installed or not in PATH${NC}"
        exit 1
    fi
    if ! docker compose version >/dev/null 2>&1; then
        echo -e "${RED}❌ Docker Compose is not available${NC}"
        exit 1
    fi
}

show_config() {
    echo -e "${BLUE}Current Configuration:${NC}"
    echo "  Project: $PROJECT_NAME"
    echo "  Site Dir: $WP_PROJECT_DIR"
    echo "  IP: $IP"
    echo "  Nginx Port: $NGINX_PORT"
    echo "  DB Port: $DB_PORT"
    if [ "${1:-}" == "debug" ]; then
        echo "  phpMyAdmin Port: $PMA_PORT"
    fi
    echo ""
}

show_help() {
    echo "Usage: ./start.sh [OPTIONS]"
    echo ""
    echo "Options:"
    echo "  -d, --debug     Run with phpMyAdmin (debug mode)"
    echo "  -p, --prod      Run in production mode (without pma)"
    echo "  -s, --stop      Stop all containers"
    echo "  -r, --restart   Restart all containers"
    echo "  -l, --logs      Show logs"
    echo "  -c, --clean     Remove containers and database data (caution!)"
    echo "  --reset-env     Reset .env file (keeps DB credentials if data exists)"
    echo "  --fresh         Remove DB data, containers and reset .env (keeps public_html)"
    echo "  -h, --help      Show this help message"
    echo ""
    echo "Initial database:"
    echo "  Place an exported dump (e.g. initial.sql.gz) in config/db/init/"
    echo "  and run ./start.sh --fresh to import it on first DB initialization."
    echo ""
    echo "Examples:"
    echo "  ./start.sh              # Run in production mode (no pma)"
    echo "  ./start.sh --debug      # Run with phpMyAdmin"
    echo "  ./start.sh --stop       # Stop all services"
    echo "  ./start.sh --reset-env  # Regenerate .env (preserves DB credentials)"
}

reset_env() {
    local preserve_mode="${1:-auto}"
    local old_db_name="${DB_NAME:-}"
    local old_db_user="${DB_USER:-}"
    local old_db_password="${DB_PASSWORD:-}"
    local old_db_root_password="${DB_ROOT_PASSWORD:-}"
    local old_table_prefix="${TABLE_PREFIX:-}"

    echo -e "${YELLOW}🔄 Resetting .env file...${NC}"

    if [ -f .env ]; then
        local backup=".env.backup.$(date +%Y%m%d_%H%M%S)"
        cp .env "$backup"
        chmod 600 "$backup"
        echo -e "${GREEN}✓ Backed up old .env to $backup${NC}"
        rm .env
    fi

    if [ "$preserve_mode" = "auto" ] && db_data_exists && [ -n "$old_db_password" ] && [ -n "$old_db_root_password" ]; then
        echo -e "${YELLOW}ℹ️  Existing database data detected; preserving DB credentials${NC}"
        write_env_file \
            "${old_db_name:-wordpress}" \
            "${old_db_user:-wpuser}" \
            "$old_db_password" \
            "$old_db_root_password" \
            "${old_table_prefix:-wp_}"
    else
        write_env_file
    fi

    echo -e "${GREEN}✓ .env file regenerated${NC}"
    prompt_edit_env
}

fresh_start() {
    echo -e "${RED}🗑️  Performing fresh start...${NC}"
    echo -e "${YELLOW}This will remove all containers, database data (dbData/), and reset .env${NC}"
    echo -e "${YELLOW}public_html/ will be kept.$NC"
    local reply
    read -r -p "Are you sure? (y/N): " -n 1 reply
    echo
    if [[ "$reply" =~ ^[Yy]$ ]]; then
        echo -e "${YELLOW}Removing containers, volumes, and database data...${NC}"
        docker compose --profile debug down -v --remove-orphans
        clean_db_data
        echo -e "${GREEN}✓ Cleanup complete${NC}"

        reset_env false

        echo ""
        echo -e "${GREEN}✓ Fresh start prepared!${NC}"
        echo -e "${YELLOW}Run ./start.sh again to start containers${NC}"
        exit 0
    else
        echo -e "${YELLOW}Cancelled${NC}"
        exit 0
    fi
}

stop_containers() {
    echo -e "${YELLOW}Stopping containers...${NC}"
    docker compose --profile debug down --remove-orphans
    echo -e "${GREEN}Containers stopped${NC}"
}

show_logs() {
    echo -e "${YELLOW}Showing logs (Ctrl+C to exit)...${NC}"
    docker compose --profile debug logs -f
}

clean_all() {
    echo -e "${RED}WARNING: This will remove all containers, networks, volumes and database data!${NC}"
    echo -e "${YELLOW}Database data in dbData/ will be LOST!${NC}"
    local reply
    read -r -p "Are you sure? (y/N): " -n 1 reply
    echo
    if [[ "$reply" =~ ^[Yy]$ ]]; then
        echo -e "${YELLOW}Removing containers, volumes, and database data...${NC}"
        docker compose --profile debug down -v --remove-orphans
        clean_db_data
        echo -e "${GREEN}Cleanup complete${NC}"
    else
        echo -e "${YELLOW}Cancelled${NC}"
    fi
}

show_initial_dump_notice() {
    local dumps
    dumps="$(find config/db/init -maxdepth 1 -type f \( -name '*.sql' -o -name '*.sql.gz' -o -name '*.sh' \) -print 2>/dev/null)"
    if [ -n "$dumps" ] && ! db_data_exists; then
        echo -e "${BLUE}ℹ️  Initial database dump(s) found; they will be imported on first initialization:${NC}"
        echo "$dumps" | sed 's/^/    /'
        echo ""
    fi
}

show_urls() {
    local mode="${1:-prod}"
    echo -e "${GREEN}Access URL(s):${NC}"
    echo "  Website:     http://$IP:$NGINX_PORT"
    if [ "$mode" = "debug" ]; then
        echo "  phpMyAdmin:  http://$IP:$PMA_PORT"
    fi
    echo "  MySQL:       mysql -h $IP -P $DB_PORT -u $DB_USER -p"
    echo ""
    echo -e "${BLUE}Database Credentials:${NC}"
    echo "  Database: $DB_NAME"
    echo "  User: $DB_USER"
    echo "  Password: (see .env file)"
    echo ""
}

start_services() {
    local mode="${1:-prod}"
    require_docker
    apply_defaults
    show_config "$mode"
    mkdir -p "$WP_PROJECT_DIR"
    show_initial_dump_notice

    if [ "$mode" = "debug" ]; then
        echo -e "${GREEN}Starting in DEBUG mode (with phpMyAdmin)...${NC}"
        if ! docker compose --profile debug up -d --build; then
            echo -e "${RED}❌ Failed to start containers. Check ports in .env and Docker logs.${NC}"
            exit 1
        fi
        echo -e "${GREEN}✓ Services started in debug mode!${NC}"
    else
        # Make sure phpMyAdmin from a previous debug run is not left running.
        docker compose --profile debug stop pma >/dev/null 2>&1 || true
        docker compose --profile debug rm -f pma >/dev/null 2>&1 || true
        echo -e "${GREEN}Starting in PRODUCTION mode (without phpMyAdmin)...${NC}"
        if ! docker compose up -d --build; then
            echo -e "${RED}❌ Failed to start containers. Check ports in .env and Docker logs.${NC}"
            exit 1
        fi
        echo -e "${GREEN}✓ Services started in production mode!${NC}"
    fi
    echo ""
    show_urls "$mode"
    echo -e "${YELLOW}To view logs: ./start.sh --logs${NC}"
    echo -e "${YELLOW}To stop:      ./start.sh --stop${NC}"
}

# Parse command before touching .env so --help/unknown flags stay side-effect free.
COMMAND="${1:-}"
if [ $# -gt 0 ]; then shift; fi

ACTION=""
MODE="prod"
case "$COMMAND" in
    "")
        ACTION="start"
        MODE="prod"
        ;;
    -d|--debug)
        ACTION="start"
        MODE="debug"
        ;;
    -p|--prod)
        ACTION="start"
        MODE="prod"
        ;;
    -s|--stop)
        ACTION="stop"
        ;;
    -r|--restart)
        ACTION="restart"
        ;;
    -l|--logs)
        ACTION="logs"
        ;;
    -c|--clean)
        ACTION="clean"
        ;;
    --reset-env)
        ACTION="reset-env"
        ;;
    --fresh)
        ACTION="fresh"
        ;;
    -h|--help)
        show_help
        exit 0
        ;;
    *)
        echo -e "${RED}❌ Unknown option: $COMMAND${NC}"
        show_help
        exit 1
        ;;
esac

if [ $# -gt 0 ]; then
    echo -e "${RED}❌ Unexpected argument(s): $*${NC}"
    show_help
    exit 1
fi

case "$ACTION" in
    reset-env)
        # Load existing credentials (if any) before deciding what to preserve.
        if [ -f .env ]; then
            set -a
            # shellcheck disable=SC1091
            source .env
            set +a
        fi
        reset_env auto
        exit 0
        ;;
    fresh)
        require_docker
        if [ -f .env ]; then
            set -a
            # shellcheck disable=SC1091
            source .env
            set +a
            apply_defaults
        fi
        fresh_start
        ;;
    *)
        require_docker
        load_env
        validate_env
        apply_defaults
        ;;
esac

case "$ACTION" in
    start)
        start_services "$MODE"
        ;;
    stop)
        stop_containers
        ;;
    restart)
        DEBUG_WAS_RUNNING=false
        if [ -n "$(docker compose --profile debug ps --status running -q pma 2>/dev/null)" ]; then
            DEBUG_WAS_RUNNING=true
        fi
        stop_containers
        echo ""
        if [ "$DEBUG_WAS_RUNNING" = true ]; then
            echo -e "${GREEN}Restarting in DEBUG mode...${NC}"
            if ! docker compose --profile debug up -d --build; then
                echo -e "${RED}❌ Failed to restart containers. Check ports in .env and Docker logs.${NC}"
                exit 1
            fi
            echo -e "${GREEN}✓ Restart complete${NC}"
            echo ""
            show_urls debug
        else
            echo -e "${GREEN}Restarting in PRODUCTION mode...${NC}"
            if ! docker compose up -d --build; then
                echo -e "${RED}❌ Failed to restart containers. Check ports in .env and Docker logs.${NC}"
                exit 1
            fi
            echo -e "${GREEN}✓ Restart complete${NC}"
            echo ""
            show_urls prod
        fi
        ;;
    logs)
        show_logs
        ;;
    clean)
        clean_all
        ;;
esac
