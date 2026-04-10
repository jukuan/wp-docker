#!/bin/bash

# Colors for output
RED='\033[0;31m'
GREEN='\033[0;32m'
YELLOW='\033[1;33m'
BLUE='\033[0;34m'
NC='\033[0m' # No Color

# Function to generate .env file if not exists
generate_env_file() {
    if [ ! -f .env ]; then
        echo -e "${YELLOW}📝 .env file not found. Generating default configuration...${NC}"

        # Generate random passwords
        DB_ROOT_PASSWORD=$(openssl rand -base64 16 | tr -d "=+/" | cut -c1-16)
        DB_PASSWORD=$(openssl rand -base64 16 | tr -d "=+/" | cut -c1-16)

        cat > .env << EOF
# Project Configuration
PROJECT_NAME=app
IP=127.0.0.1

# Ports
NGINX_PORT=9000
PMA_PORT=8082
DB_PORT=3306

# Database Configuration
DB_NAME=wordpress
DB_USER=wpuser
DB_PASSWORD=${DB_PASSWORD}
DB_ROOT_PASSWORD=${DB_ROOT_PASSWORD}
TABLE_PREFIX=wp_

# WordPress Configuration
WP_DEBUG=false
WP_DEBUG_LOG=false
WP_DEBUG_DISPLAY=false
EOF

        echo -e "${GREEN}✓ .env file created with secure random passwords${NC}"
        echo -e "${BLUE}📋 Database credentials saved in .env file${NC}"
        echo -e "${YELLOW}⚠️  Please review and adjust .env file if needed${NC}"
        echo ""

        # Ask if user wants to edit .env now
        read -p "Do you want to edit .env now? (y/N): " -n 1 -r
        echo
        if [[ $REPLY =~ ^[Yy]$ ]]; then
            ${EDITOR:-nano} .env
        fi
    else
        echo -e "${GREEN}✓ Using existing .env file${NC}"
    fi
}

# Function to validate required environment variables
validate_env() {
    local missing_vars=()

    # Check required variables
    if [ -z "${DB_NAME:-}" ]; then missing_vars+=("DB_NAME"); fi
    if [ -z "${DB_USER:-}" ]; then missing_vars+=("DB_USER"); fi
    if [ -z "${DB_PASSWORD:-}" ]; then missing_vars+=("DB_PASSWORD"); fi
    if [ -z "${DB_ROOT_PASSWORD:-}" ]; then missing_vars+=("DB_ROOT_PASSWORD"); fi

    if [ ${#missing_vars[@]} -ne 0 ]; then
        echo -e "${RED}❌ Missing required environment variables: ${missing_vars[*]}${NC}"
        echo -e "${YELLOW}Please add them to .env file${NC}"
        exit 1
    fi
}

# Load .env file if exists
if [ -f .env ]; then
    set -a
    source .env
    set +a
    echo -e "${GREEN}✓ Loaded configuration from .env file${NC}"
else
    generate_env_file
    set -a
    source .env
    set +a
fi

# Validate environment variables
validate_env

# Default values (fallbacks if not set)
PROJECT_NAME=${PROJECT_NAME:-app}
IP=${IP:-127.0.0.1}
NGINX_PORT=${NGINX_PORT:-9000}
PMA_PORT=${PMA_PORT:-8082}
DB_PORT=${DB_PORT:-3306}

# Function to show current configuration
show_config() {
    echo -e "${BLUE}Current Configuration:${NC}"
    echo "  Project: $PROJECT_NAME"
    echo "  IP: $IP"
    echo "  Nginx Port: $NGINX_PORT"
    echo "  DB Port: $DB_PORT"
    if [ "${1}" == "debug" ]; then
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
    echo "  -c, --clean     Remove containers and volumes (caution!)"
    echo "  --reset-env     Reset .env file to defaults (preserves database data)"
    echo "  --fresh         Remove everything including volumes and reset .env"
    echo "  -h, --help      Show this help message"
    echo ""
    echo "Examples:"
    echo "  ./start.sh              # Run in production mode (no pma)"
    echo "  ./start.sh --debug      # Run with phpMyAdmin"
    echo "  ./start.sh --stop       # Stop all services"
    echo "  ./start.sh --reset-env  # Generate new .env with fresh passwords"
}

# Function to reset .env file
reset_env() {
    echo -e "${YELLOW}🔄 Resetting .env file...${NC}"

    # Backup existing .env if it exists
    if [ -f .env ]; then
        cp .env .env.backup.$(date +%Y%m%d_%H%M%S)
        echo -e "${GREEN}✓ Backed up old .env to .env.backup.*${NC}"
        rm .env
    fi

    generate_env_file
}

# Function for fresh start (remove everything)
fresh_start() {
    echo -e "${RED}🗑️  Performing fresh start...${NC}"
    echo -e "${YELLOW}This will remove all containers, volumes, and reset .env${NC}"
    read -p "Are you sure? (y/N): " -n 1 -r
    echo
    if [[ $REPLY =~ ^[Yy]$ ]]; then
        echo -e "${YELLOW}Removing containers, volumes, and networks...${NC}"
        docker compose down -v
        echo -e "${GREEN}✓ Cleanup complete${NC}"

        # Reset .env
        reset_env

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
    docker compose down
    echo -e "${GREEN}Containers stopped${NC}"
}

show_logs() {
    echo -e "${YELLOW}Showing logs (Ctrl+C to exit)...${NC}"
    docker compose logs -f
}

clean_all() {
    echo -e "${RED}WARNING: This will remove all containers, networks, and volumes!${NC}"
    echo -e "${YELLOW}Database data will be LOST!${NC}"
    read -p "Are you sure? (y/N): " -n 1 -r
    echo
    if [[ $REPLY =~ ^[Yy]$ ]]; then
        echo -e "${YELLOW}Removing containers, volumes, and networks...${NC}"
        docker compose down -v
        echo -e "${GREEN}Cleanup complete${NC}"
    else
        echo -e "${YELLOW}Cancelled${NC}"
    fi
}

case "${1:-}" in
    -d|--debug)
        echo -e "${GREEN}Starting in DEBUG mode (with phpMyAdmin)...${NC}"
        show_config "debug"

        # Run with pma profile
        docker compose --profile debug up -d

        echo -e "${GREEN}✓ Services started in debug mode!${NC}"
        echo ""
        echo -e "${GREEN}Access URLs:${NC}"
        echo "  Website:     http://$IP:$NGINX_PORT"
        echo "  phpMyAdmin:  http://$IP:$PMA_PORT"
        echo "  MySQL:       mysql -h $IP -P $DB_PORT -u $DB_USER -p"
        echo ""
        echo -e "${BLUE}Database Credentials:${NC}"
        echo "  Database: $DB_NAME"
        echo "  User: $DB_USER"
        echo "  Password: (see .env file)"
        echo ""
        echo -e "${YELLOW}To view logs: ./start.sh --logs${NC}"
        echo -e "${YELLOW}To stop:      ./start.sh --stop${NC}"
        ;;

    -p|--prod)
        echo -e "${GREEN}Starting in PRODUCTION mode (without phpMyAdmin)...${NC}"
        show_config

        # Run without pma profile
        docker compose up -d

        echo -e "${GREEN}✓ Services started in production mode!${NC}"
        echo ""
        echo -e "${GREEN}Access URL:${NC}"
        echo "  Website: http://$IP:$NGINX_PORT"
        echo ""
        echo -e "${YELLOW}To view logs: ./start.sh --logs${NC}"
        echo -e "${YELLOW}To stop:      ./start.sh --stop${NC}"
        ;;

    -s|--stop)
        stop_containers
        ;;

    -r|--restart)
        stop_containers
        echo ""
        # Check if debug mode was previously used
        if docker compose ps | grep -q "pma"; then
            echo -e "${GREEN}Restarting in DEBUG mode...${NC}"
            docker compose --profile debug up -d
        else
            echo -e "${GREEN}Restarting in PRODUCTION mode...${NC}"
            docker compose up -d
        fi
        echo -e "${GREEN}✓ Restart complete${NC}"
        ;;

    -l|--logs)
        show_logs
        ;;

    -c|--clean)
        clean_all
        ;;

    --reset-env)
        reset_env
        ;;

    --fresh)
        fresh_start
        ;;

    -h|--help)
        show_help
        ;;

    *)
        # Default - run production mode
        echo -e "${GREEN}Starting in PRODUCTION mode (default)...${NC}"
        echo -e "${YELLOW}Use --debug to run with phpMyAdmin${NC}"
        echo ""
        docker compose up -d

        echo -e "${GREEN}✓ Services started!${NC}"
        echo ""
        echo -e "${GREEN}Access URL:${NC}"
        echo "  Website: http://$IP:$NGINX_PORT"
        echo ""
        echo -e "${BLUE}Database Credentials:${NC}"
        echo "  Database: $DB_NAME"
        echo "  User: $DB_USER"
        echo "  Password: (see .env file)"
        echo ""
        echo -e "${YELLOW}For phpMyAdmin: ./start.sh --debug${NC}"
        echo -e "${YELLOW}To view logs:    ./start.sh --logs${NC}"
        echo -e "${YELLOW}To stop:         ./start.sh --stop${NC}"
        ;;
esac
