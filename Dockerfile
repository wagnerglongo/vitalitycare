FROM php:8.3-apache
RUN apt-get update && apt-get install -y --no-install-recommends libzip-dev \
    && docker-php-ext-install pdo_mysql zip \
    && a2enmod headers \
    && rm -rf /var/lib/apt/lists/*
COPY . /var/www/html/
