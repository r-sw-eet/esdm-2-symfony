<?php

declare(strict_types=1);

namespace Esdm\Generator\Adapter\Common;

use Esdm\Generator\Adapter\GeneratedProject;

/**
 * The production HTTP server both PHP targets ship: FrankenPHP in worker mode, driven by the
 * worker runner built into symfony/runtime 7.4 (picked when FRANKENPHP_WORKER is set). The
 * same image runs the background consoles, which override the command.
 */
final class FrankenPhp
{
    /** The port the api listens on inside the container; C4 and the bench map it. */
    public const PORT = 8000;

    /** @param list<string> $extensions passed to install-php-extensions */
    public static function add(GeneratedProject $project, array $extensions): void
    {
        $project->add('Dockerfile', self::dockerfile($extensions));
        $project->add('docker/php/app.ini', self::phpIni());
        $project->add('config/preload.php', self::preload());
    }

    /** @param list<string> $extensions */
    public static function dockerfile(array $extensions): string
    {
        $port = self::PORT;
        $ext = implode(' ', $extensions);

        return <<<DOCKER
        # FrankenPHP in worker mode on :{$port}, one booted kernel per thread, APP_CPUS threads (bin/role).
        # The worker role runs from this same image (APP_ROLE=worker).
        FROM dunglas/frankenphp:1-php8.3

        RUN install-php-extensions {$ext} zip \\
            && cp "\$PHP_INI_DIR/php.ini-production" "\$PHP_INI_DIR/php.ini"

        COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

        ENV APP_ENV=prod \\
            APP_DEBUG=0 \\
            SERVER_NAME=:{$port} \\
            FRANKENPHP_CONFIG="worker /app/public/index.php"

        WORKDIR /app
        COPY composer.json ./
        RUN composer install --no-dev --no-autoloader --no-scripts --no-interaction --prefer-dist --no-progress

        COPY . .
        RUN composer dump-autoload --no-dev --classmap-authoritative --no-interaction \\
            && php bin/console cache:warmup \\
            && cp docker/php/app.ini "\$PHP_INI_DIR/conf.d/zz-app.ini"

        RUN install -m 0755 bin/ops /usr/local/bin/ops && chmod 0755 bin/role

        EXPOSE {$port}
        # every second while it starts, every 30 s once it answers (Docker Engine 25 or later)
        HEALTHCHECK --interval=30s --timeout=5s --retries=3 --start-period=120s --start-interval=1s \\
            CMD curl -fsS -o /dev/null http://localhost:{$port}/health || exit 1
        # one image, two roles (APP_ROLE api, worker or all): see bin/role
        CMD ["/app/bin/role"]

        DOCKER;
    }

    /** The entry point of both roles: the api probes its stores and serves, the worker runs every lane. */
    public static function roleScript(bool $storeServer = false): string
    {
        $script = <<<'SH'
        #!/bin/sh
        # APP_ROLE=api serves HTTP, worker runs the subscriptions, all does both (local debugging only).
        set -e
        cd /app

        # HTTP threads start at the container's CPU budget and grow to 10 under load, so up to 10
        # requests wait on the stores at once
        threads="${APP_CPUS:-2}"
        # the global cap leaves room beside the worker's 10 for the server's own non-worker threads
        export FRANKENPHP_CONFIG="num_threads ${threads}
        max_threads 16
        worker {
          file /app/public/index.php
          num ${threads}
          max_threads 10
        }"

        __STORE_SERVER__
        main() {
          case "$1" in
            api)
              __SERVE__php bin/console app:boot
              exec frankenphp run --config /etc/frankenphp/Caddyfile
              ;;
            worker)
              __SERVE__exec php bin/console app:worker
              ;;
            all)
              __SERVE__php bin/console app:boot
              php bin/console app:worker &
              exec frankenphp run --config /etc/frankenphp/Caddyfile
              ;;
            *)
              echo "APP_ROLE must be api, worker or all, not '$1'" >&2
              exit 64
              ;;
          esac
        }

        main "${APP_ROLE:-}"

        SH;

        if (!$storeServer) {
            return str_replace(["__STORE_SERVER__\n", '__SERVE__'], '', $script);
        }

        return str_replace(['__STORE_SERVER__', '__SERVE__'], [
            <<<'SH'
            # one store server per container: every process of the role shares its pool and its group commit
            export EVENTSTORE_SERVER=/tmp/eventstore.sock
            serve_store() {
              while :; do php bin/console app:event-store-server || true; sleep 1; done
            }

            SH,
            "serve_store &\n      ",
        ], $script);
    }

    /** The repair CLI on the PATH of both roles: `ops status`, `retry`, `skip`, `retry-instance`, `skip-instance`. */
    public static function opsScript(): string
    {
        return <<<'SH'
        #!/bin/sh
        exec php /app/bin/console app:ops --no-debug "$@"

        SH;
    }

    public static function phpIni(): string
    {
        return <<<'INI'
        ; Production PHP settings for the FrankenPHP worker (the CLI consoles keep opcache off).
        expose_php = Off
        realpath_cache_size = 4096K
        realpath_cache_ttl = 600

        opcache.enable = 1
        opcache.enable_cli = 0
        opcache.memory_consumption = 256
        opcache.interned_strings_buffer = 16
        opcache.max_accelerated_files = 20000
        ; the image is immutable: never stat a file again
        opcache.validate_timestamps = 0
        opcache.preload = /app/config/preload.php
        opcache.preload_user = root

        INI;
    }

    public static function preload(): string
    {
        return <<<'PHP'
        <?php

        // The class list Symfony writes while warming the prod container cache.
        if (file_exists(dirname(__DIR__) . '/var/cache/prod/App_KernelProdContainer.preload.php')) {
            require dirname(__DIR__) . '/var/cache/prod/App_KernelProdContainer.preload.php';
        }

        PHP;
    }
}
