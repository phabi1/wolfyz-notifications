FROM php:8.2-apache

RUN apt-get update && apt-get install -y libzip-dev zip unzip git \
    && docker-php-ext-install zip pdo pdo_mysql \
    && a2enmod rewrite

COPY default.conf /etc/apache2/sites-available/000-default.conf
COPY --from=composer/composer /usr/bin/composer /usr/bin/composer

# Emails are published with their attachments (base64 in the JSON body)
RUN { echo 'post_max_size=20M'; } > /usr/local/etc/php/conf.d/notifications.ini

WORKDIR /app

COPY . /app
RUN chown -R www-data:www-data /app \
    && chmod -R 755 /app \
    && chmod +x /app/docker-entrypoint.sh

EXPOSE 80

ENTRYPOINT ["/app/docker-entrypoint.sh"]
CMD ["apache2-foreground"]
