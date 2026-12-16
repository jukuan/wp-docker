FROM php:8.3-fpm-alpine3.23 AS builder

RUN set -eux; \
    apk add --no-cache --virtual .build-deps \
        $PHPIZE_DEPS \
        libjpeg-turbo-dev \
        libpng-dev \
        freetype-dev \
        libwebp-dev \
        icu-dev \
        gettext-dev \
        libxml2-dev \
        oniguruma-dev \
        imagemagick-dev \
        libzip-dev; \
    \
    docker-php-ext-configure gd \
        --with-freetype \
        --with-jpeg \
        --with-webp; \
    \
    docker-php-ext-install -j$(nproc) \
        pdo_mysql \
        mysqli \
        intl \
        gd \
        bcmath \
        opcache \
        exif \
        zip; \
    \
    pecl install imagick; \
    docker-php-ext-enable imagick; \
    \
    apk del .build-deps; \
    rm -rf /var/cache/apk/* /tmp/* /var/tmp/*

# Download WordPress core and WP-CLI so the runtime image can bootstrap a site
# without needing network access at container start.
ARG WORDPRESS_VERSION=latest
RUN set -eux; \
    apk add --no-cache --virtual .download-deps curl; \
    curl -fsSL "https://wordpress.org/${WORDPRESS_VERSION}.tar.gz" -o /tmp/wordpress.tar.gz; \
    mkdir -p /usr/src/wordpress; \
    tar -xzf /tmp/wordpress.tar.gz --strip-components=1 -C /usr/src/wordpress; \
    curl -fsSL https://raw.githubusercontent.com/wp-cli/builds/gh-pages/phar/wp-cli.phar -o /usr/local/bin/wp; \
    chmod +x /usr/local/bin/wp; \
    apk del .download-deps; \
    rm -rf /tmp/* /var/cache/apk/*

########## RUNTIME STAGE ##########
FROM php:8.3-fpm-alpine3.23

# Install runtime dependencies
RUN set -eux; \
    apk add --no-cache \
        libzip \
        imagemagick \
        libwebp \
        libjpeg-turbo \
        libpng \
        freetype \
        icu-libs \
        libxml2 \
        oniguruma

# Copy the entire extensions directory structure
COPY --from=builder /usr/local/lib/php/extensions/ /usr/local/lib/php/extensions/

# Copy PHP configuration files (including extension .ini files)
COPY --from=builder /usr/local/etc/php/conf.d/ /usr/local/etc/php/conf.d/

# WordPress core, WP-CLI, config template and bootstrap entrypoint
COPY --from=builder /usr/src/wordpress /usr/src/wordpress
COPY --from=builder /usr/local/bin/wp /usr/local/bin/wp
COPY config/php/wp-entrypoint.sh /usr/local/bin/wp-entrypoint.sh
COPY config/wordpress/wp-config-template.php /usr/local/share/wp-config-template.php
RUN chmod +x /usr/local/bin/wp-entrypoint.sh

# Security: non-root user for PHP-FPM workers
RUN set -eux; \
    addgroup -S www -g 1000; \
    adduser -S www -u 1000 -G www; \
    rm -rf /var/cache/apk/*

WORKDIR /var/www/html

EXPOSE 9000

ENTRYPOINT ["/usr/local/bin/wp-entrypoint.sh"]
CMD ["php-fpm"]
