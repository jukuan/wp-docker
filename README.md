# 🐳 WordPress Docker Starter

A production-ready Docker setup for WordPress development with Nginx, PHP 8.3-FPM, MySQL 8.4, and optional phpMyAdmin.

## ✨ Features

- **🐘 PHP 8.3** with FPM and optimized extensions
- **🚀 Nginx** Alpine-based web server
- **🗄️ MySQL 8.4** database
- **🔧 phpMyAdmin** (optional, debug mode)
- **📦 Multi-stage Docker build** for optimized images
- **🔒 Secure** non-root user for PHP-FPM
- **🎨 Custom PHP extensions**: GD, Imagick, Intl, BCmath, Opcache, Exif, ZIP, PDO MySQL, MySQLi
- **🛠️ Development ready** with easy debugging setup

## 📋 Prerequisites

- Docker Engine 20.10+
- Docker Compose 2.0+
- Git (optional)

## 🚀 Quick Start

### Clone the repository

```bash
$ git clone https://github.com/jukuan/wp-docker.git
$ cd wp-docker
```

### Run the setup
```bash
$ ./start.sh
```

### Project structure
wordpress-docker-starter/
├── config/
│   ├── php/
│   │   └── Dockerfile              # PHP-FPM multi-stage build
│   ├── nginx/
│   │   └── nginx.conf              # Nginx configuration
│   ├── db/
│   │   └── init/                   # Database initialization scripts
│   └── pma/
│       ├── php.ini                 # phpMyAdmin PHP config
│       └── config.php              # phpMyAdmin custom config
├── public_html/                    # WordPress files (mount point)
├── dbData/                         # MySQL data (auto-created)
├── docker-compose.yml              # Docker Compose configuration
├── .env                            # Environment variables (auto-generated)
├── start.sh                        # Main control script
├── setup.sh                        # Setup the project
└── README.md                       # This file

### Docker commands
```bash
# Start with phpMyAdmin, both commands do the same
$ docker compose --profile debug up -d
$ ./start.sh --debug
```

#### Backup Database
```bash
$ docker exec -it app-db mysqldump -u root -p${DB_ROOT_PASSWORD} ${DB_NAME} > backup.sql
```

#### Restore Database
```bash
cat backup.sql | docker exec -i app-db mysql -u root -p${DB_ROOT_PASSWORD} ${DB_NAME}
```

### Environment Variables (.env)

The .env file is auto-generated on first run of setup.sh or start.sh (if you need that). 
You can always modify .env file as needed, see .env.sample as example.

### License
MIT License - feel free to use this for personal or commercial projects.
