# The PHP of the generated apps with the packages of both targets in /opt/app, so a test runs an app without an install.
FROM dunglas/frankenphp:1-php8.3

RUN install-php-extensions mongodb pcntl pdo_pgsql raphf pq zip \
    && cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini" \
    && echo 'memory_limit = 1G' > "$PHP_INI_DIR/conf.d/zz-tests.ini"

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /opt/app
COPY composer.json ./
RUN composer install --no-interaction --prefer-dist --no-progress

# for the tests alone: a stand-in for a store resets its connections
RUN install-php-extensions sockets

# the check of the module map is Python
RUN apt-get update && apt-get install -y --no-install-recommends python3 && rm -rf /var/lib/apt/lists/*
