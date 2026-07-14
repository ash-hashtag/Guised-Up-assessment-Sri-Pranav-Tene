#!/bin/sh
set -e

# Run composer install if vendor doesn't exist or is empty
if [ ! -d "vendor" ] || [ -z "$(ls -A vendor)" ]; then
    echo "Installing Composer dependencies..."
    composer install --no-interaction --prefer-dist
fi

# Ensure .env exists
if [ ! -f ".env" ]; then
    echo "Creating .env file from .env.example..."
    cp .env.example .env
    php artisan key:generate
fi

# Wait for DB to be ready
echo "Checking database connection..."
php -r "
\$tries = 0;
while (\$tries < 20) {
    try {
        new PDO('pgsql:host=db;port=5432;dbname=guised_up', 'guised_user', 'guised_password');
        echo 'Database is ready!' . PHP_EOL;
        exit(0);
    } catch (Exception \$e) {
        \$tries++;
        echo 'Waiting for database to be ready (attempt ' . \$tries . '/20)...' . PHP_EOL;
        sleep(2);
    }
}
exit(1);
"

# Run migrations
echo "Running database migrations..."
php artisan migrate --force

# Run seeders
echo "Running database seeders..."
php artisan db:seed --force || echo "Database seeding skipped (already seeded or failed)."


# Start the application server
echo "Starting Laravel server..."
exec php artisan serve --host=0.0.0.0 --port=8000
