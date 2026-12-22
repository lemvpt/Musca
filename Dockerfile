# Musca: PHP 8.3 + Apache. The database and encryption key live in the /data volume.
FROM php:8.3-apache

LABEL org.opencontainers.image.title="Musca" \
      org.opencontainers.image.description="Daily discovery playlists from your Jellyfin library" \
      org.opencontainers.image.source="https://github.com/lemvpt/Musca" \
      org.opencontainers.image.licenses="CC-BY-SA-4.0"

# MySQL / MariaDB support (SQLite, curl, mbstring and openssl are already in the base image).
RUN docker-php-ext-install pdo_mysql \
 && a2enmod rewrite headers remoteip \
 # Let Musca's .htaccess files block app/, config/ and data/.
 && sed -i '/<Directory \/var\/www\/>/,/<\/Directory>/ s/AllowOverride None/AllowOverride All/' /etc/apache2/apache2.conf \
 && mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"

COPY docker/php.ini "$PHP_INI_DIR/conf.d/musca.ini"
COPY docker/apache-musca.conf /etc/apache2/conf-enabled/musca.conf

COPY --chown=www-data:www-data . /var/www/html/
RUN rm -rf /var/www/html/docker /var/www/html/Dockerfile /var/www/html/compose.yaml \
 && mkdir -p /data && chown www-data:www-data /data && chmod 750 /data

ENV MUSCA_DATA_DIR=/data
VOLUME /data
EXPOSE 80

HEALTHCHECK --interval=1m --timeout=10s --start-period=20s \
  CMD php -r 'exit(@file_get_contents("http://127.0.0.1/api/auth.php?action=me") === false ? 1 : 0);'
