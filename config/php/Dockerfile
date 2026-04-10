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

# Copy custom PHP config (comment if not needed)
# COPY config/php/*.conf /usr/local/etc/php/conf.d/

# No need to run docker-php-ext-enable since extensions are already enabled in builder
# Just verify they exist
RUN set -eux; \
    ls -la /usr/local/lib/php/extensions/; \
    ls -la /usr/local/etc/php/conf.d/; \
    rm -rf /var/cache/apk/*

# Security: non-root user
RUN set -eux; \
    addgroup -S www -g 1000; \
    adduser -S www -u 1000 -G www

WORKDIR /var/www/html
USER www

EXPOSE 9000
CMD ["php-fpm"]