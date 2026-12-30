FROM php:8.3-cli-bookworm AS minimal

FROM minimal AS no-zip
RUN docker-php-ext-install -j1 pdo_mysql

FROM no-zip AS no-gd
RUN apt-get update \
    && apt-get install -y --no-install-recommends libzip-dev \
    && docker-php-ext-install -j1 zip \
    && rm -rf /var/lib/apt/lists/*

FROM no-gd AS full
RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        git unzip libjpeg62-turbo-dev libpng-dev libwebp-dev libavif-dev \
    && docker-php-ext-configure gd --with-jpeg --with-webp --with-avif \
    && docker-php-ext-install -j1 gd \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /app

EXPOSE 8080

CMD ["php", "-S", "0.0.0.0:8080", "-t", "public", "public/router.php"]
