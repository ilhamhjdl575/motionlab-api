FROM php:8.5-apache

# Install unzip for Composer and clean up apt cache
RUN apt-get update \
    && apt-get install -y --no-install-recommends unzip \
    && rm -rf /var/lib/apt/lists/*

# Enable Apache mod_rewrite and set DocumentRoot to /var/www/html/public
ENV APACHE_DOCUMENT_ROOT=/var/www/html/public
RUN a2enmod rewrite \
    && sed -ri -e 's!/var/www/html!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/sites-available/*.conf \
    && sed -ri -e 's!/var/www/!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/apache2.conf /etc/apache2/conf-available/*.conf \
    && printf '<Directory %s>\n    AllowOverride None\n    Require all granted\n    FallbackResource /index.php\n</Directory>\n' "${APACHE_DOCUMENT_ROOT}" > /etc/apache2/conf-available/slim.conf \
    && a2enconf slim

WORKDIR /var/www/html

# Copy Composer binary and install PHP dependencies first for better layer caching
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
COPY composer.json composer.lock ./
RUN composer install --no-dev --optimize-autoloader --no-interaction --no-progress

# Copy application source
COPY public ./public
COPY src ./src

# Render injects $PORT (defaults to 10000)
EXPOSE 10000
CMD ["sh", "-c", "sed -i \"s/Listen 80/Listen ${PORT:-10000}/\" /etc/apache2/ports.conf && sed -i \"s/:80/:${PORT:-10000}/\" /etc/apache2/sites-available/000-default.conf && apache2-foreground"]
