# PHP 8 + Apache
FROM php:8.2-apache

# Install SQLite extensions (SQLite3 class + PDO_SQLite)
RUN apt-get update && apt-get install -y --no-install-recommends \
      libsqlite3-0 libsqlite3-dev curl \
  && docker-php-ext-install -j$(nproc) sqlite3 pdo_sqlite \
  && rm -rf /var/lib/apt/lists/*

# Basic PHP config (tweak as needed)
RUN { \
      echo "upload_max_filesize=16M"; \
      echo "post_max_size=16M"; \
      echo "memory_limit=256M"; \
      echo "max_execution_time=60"; \
    } > /usr/local/etc/php/conf.d/uploads.ini

# Keep default Apache docroot: /var/www/html
# Enable recommended Apache modules (rewrite not required but harmless)
RUN a2enmod headers rewrite

# Copy entrypoint and make it executable
COPY docker-entrypoint.sh /usr/local/bin/docker-entrypoint.sh
RUN chmod +x /usr/local/bin/docker-entrypoint.sh

# Use our entrypoint to prepare the data dir
ENTRYPOINT ["/usr/local/bin/docker-entrypoint.sh"]

# Apache as the main process
CMD ["apache2-foreground"]
