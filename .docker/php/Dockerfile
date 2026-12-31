# Keep the complete image reference together so Renovate can update it atomically.
ARG PHP_IMAGE=php:8.5-fpm@sha256:e4a0ce80fc551507e3cd4181d23bb29f6fcc7dd1e03421126abe57a5603320a2
FROM ${PHP_IMAGE}

RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        git \
        libzip-dev \
        procps \
        unzip \
    && rm -rf /var/lib/apt/lists/*

# Pin the extension installer rather than downloading a mutable latest binary.
COPY --from=ghcr.io/mlocati/php-extension-installer:2.13.4@sha256:584fcc217b94a10187367552f6571cd8680ee4bf22bd752f1087a7d55e35e7de /usr/bin/install-php-extensions /usr/local/bin/install-php-extensions
RUN install-php-extensions \
    bcmath \
    calendar \
    gd \
    intl \
    mysqli \
    pdo \
    pdo_mysql \
    pdo_pgsql \
    pgsql \
    sockets \
    xdebug \
    zip \
    @composer \
    && rm /usr/local/bin/install-php-extensions

# Available for development, disabled by default to avoid debug overhead.
ENV XDEBUG_MODE=off

COPY config/php.ini /usr/local/etc/php/conf.d/

WORKDIR /app

COPY entrypoint.sh /usr/local/bin/entrypoint.sh
ENTRYPOINT [ "bash", "/usr/local/bin/entrypoint.sh" ]