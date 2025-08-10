#!/usr/bin/env bash
set -e

# Ensure data directory exists and is writable by Apache
DOCROOT="/var/www/html"
DATADIR="${DOCROOT}/data"

mkdir -p "$DATADIR" || true

# Try to set ownership; if bind-mount prevents chown, relax permissions
if chown -R www-data:www-data "$DATADIR" 2>/dev/null; then
  :
else
  chmod -R 777 "$DATADIR" || true
fi

exec "$@"
