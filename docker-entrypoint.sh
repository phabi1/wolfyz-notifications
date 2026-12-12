#!/bin/sh
set -e

if [ -f "/app/composer.json" ] && [ ! -d "/app/vendor" ]; then
    composer install --no-interaction --no-progress --working-dir=/app
fi

mkdir -p /app/storage
chown www-data:www-data /app/storage

# Wait for MySQL, then apply pending migrations
if [ -n "$DB_HOST" ] && [ -z "$NOTIFICATIONS_SKIP_MIGRATIONS" ]; then
    echo "Waiting for database at $DB_HOST:$DB_PORT..."
    for i in $(seq 1 30); do
        if php -r "new PDO('mysql:host=$DB_HOST;port=$DB_PORT', getenv('DB_USERNAME'), getenv('DB_PASSWORD'));" 2>/dev/null; then
            break
        fi
        sleep 1
    done
    /app/vendor/bin/phinx migrate --configuration /app/phinx.php

    # Development: access key of the API, from the environment
    if [ -n "$NOTIFICATIONS_BOOTSTRAP_KEY_ID" ] && [ -n "$NOTIFICATIONS_BOOTSTRAP_SECRET" ]; then
        php /app/bin/console key:create "${NOTIFICATIONS_BOOTSTRAP_KEY_NAME:-api}" \
            --key-id="$NOTIFICATIONS_BOOTSTRAP_KEY_ID" --secret="$NOTIFICATIONS_BOOTSTRAP_SECRET" --if-not-exists
    fi
fi

exec "$@"
