# Local mirror of the SiteGround stack for craft/ (PHP 8.4 + Apache; the app supports PHP 8.3 and 8.4).
FROM php:8.4-apache

RUN apt-get update \
    && apt-get install -y --no-install-recommends libpng-dev libjpeg62-turbo-dev libfreetype6-dev libonig-dev libzip-dev unzip \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install -j"$(nproc)" pdo_mysql gd mbstring zip \
    && rm -rf /var/lib/apt/lists/* \
    && php -r 'exit(extension_loaded("sodium") ? 0 : 1);' \
    && a2enmod rewrite headers

# craft/.htaccess carries the rewrite rules, CSP and file deny rules.
RUN printf '<Directory /var/www/html/craft>\n    AllowOverride All\n    Require all granted\n    DirectoryIndex /craft/coins/create-crypto-token.php\n</Directory>\n' \
        > /etc/apache2/conf-available/craft.conf \
    && a2enconf craft

# Composer deps live in the image and are copied into the craft_vendor volume on first start.
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
WORKDIR /var/www/html/craft
COPY craft/composer.json craft/composer.lock ./
RUN composer install --no-dev --no-interaction --no-progress --optimize-autoloader \
    && rm composer.json composer.lock \
    && mkdir -p storage/logs storage/temp storage/sessions \
    && chown -R www-data:www-data storage vendor
