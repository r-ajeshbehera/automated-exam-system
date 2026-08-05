FROM php:8.2-apache

RUN apt-get update && apt-get install -y \
    libzip-dev \
    libpng-dev \
    unzip \
    git \
    && docker-php-ext-install mysqli gd zip \
    && apt-get clean && rm -rf /var/lib/apt/lists/*

RUN a2enmod rewrite

COPY docker/php/custom.ini /usr/local/etc/php/conf.d/custom.ini
COPY docker/apache/000-default.conf /etc/apache2/sites-available/000-default.conf

# Install Composer
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/html

COPY . /var/www/html/

# Install PHP dependencies (openai-php/client etc.) if composer.json is present.
# Ignored gracefully if it fails offline; the app doesn't require vendor/ to run.
RUN composer install --no-dev --no-interaction --optimize-autoloader || true

RUN mkdir -p /var/www/html/logs \
    /var/www/html/assets/uploads/profiles \
    && chown -R www-data:www-data /var/www/html/logs /var/www/html/assets/uploads

EXPOSE 80
