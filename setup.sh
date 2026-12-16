#!/bin/bash

# setup.sh - Initial setup script
echo "🔧 WordPress Docker Setup"
echo "========================"
echo ""

# Check if Docker is installed
if ! command -v docker &> /dev/null; then
    echo "❌ Docker is not installed. Please install Docker first."
    exit 1
fi

# Check if Docker Compose is available
if ! docker compose version &> /dev/null; then
    echo "❌ Docker Compose is not available. Please install Docker Compose."
    exit 1
fi

echo "✅ Docker is installed"
echo ""

# Make scripts executable
chmod +x start.sh 2>/dev/null || true
chmod +x tools/*.sh 2>/dev/null || true

echo "✅ Scripts are ready"
echo ""

./start.sh --help

echo ""
echo "📝 Next steps:"
echo "  1. Run ./start.sh to generate .env and start your WordPress site"
echo "  2. Review/edit .env if needed (./start.sh --reset-env keeps DB credentials)"
echo "  3. Run ./start.sh --debug to start with phpMyAdmin"
echo "  4. Optional: put an exported DB dump in config/db/init/ before the first start"
