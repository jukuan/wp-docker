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
chmod +x start.sh 2>/dev/null
chmod +x debug.sh 2>/dev/null
chmod +x stop.sh 2>/dev/null
chmod +x status.sh 2>/dev/null

echo "✅ Scripts are ready"
echo ""

# Run the main script which will generate .env if needed
./start.sh --help

echo ""
echo "📝 Next steps:"
echo "  1. Review/edit .env file if needed"
echo "  2. Run ./start.sh to start your WordPress site"
echo "  3. Run ./start.sh --debug to start with phpMyAdmin"
