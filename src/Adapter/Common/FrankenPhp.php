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

    /** The entry point of both roles: each part is a process, and the role ends with the first one that does. */
    public static function roleScript(bool $storeServer = false): string
    {
        $server = !$storeServer ? '' : <<<'SH'
          # one store server per container: every process of the role shares its pool and its group commit
          export EVENTSTORE_SERVER="${EVENTSTORE_SERVER:-/tmp/eventstore.sock}"
          begin 'the store server' php bin/console app:event-store-server
          store=$!

        SH . "\n";

        return strtr(<<<'SH'
        #!/bin/bash
        # APP_ROLE=api serves HTTP, worker runs the subscriptions, all does both (local debugging only).
        cd "$(dirname "${BASH_SOURCE[0]}")/.." || exit 1

        case "${APP_ROLE:-}" in
          api | worker | all) ;;
          *)
            echo "APP_ROLE must be api, worker or all, not '${APP_ROLE:-}'" >&2
            exit 64
            ;;
        esac
        APP_STARTED_AT="$(date +%s)"
        export APP_STARTED_AT

        declare -A parts
        store=
        stopping=

        begin() {
          "${@:2}" &
          parts[$!]="$1"
        }

        # the store server goes last, since the other parts still use it
        stop() {
          for part in "${!parts[@]}"; do
            [ "$part" = "$store" ] || kill -TERM "$part" 2>/dev/null
          done
        }
        trap 'stopping=1; stop' TERM INT

        # waits until a part ends; only `$1`, if given, may end with 0 while the role goes on
        watch() {
          ended=
          while [ -z "$ended" ] && [ -z "$stopping" ]; do
            wait -n -p ended "${!parts[@]}"
            code=$?
          done
          name="${parts[${ended:-0}]:-}"
          [ -z "$ended" ] || unset "parts[$ended]"
          if [ -n "$stopping" ]; then
            code=0
          elif [ "$ended" = "${1:-}" ] && [ "$code" -eq 0 ]; then
            return
          else
            echo "[role] $name ended with code $code; the role ends with it" >&2
            [ "$code" -eq 78 ] || code=1
            stop
          fi
          end "$code"
        }

        # a part that still runs then is killed: the HTTP server has broken off its requests after 8 s, a worker closes its stores
        end() {
          [ -z "$store" ] || unset "parts[$store]"
          if [ "$APP_ROLE" = api ]; then sleep 8.3 & else sleep 9 & fi
          timer=$!
          while [ ${#parts[@]} -gt 0 ]; do
            ended=
            wait -n -p ended $timer "${!parts[@]}"
            if [ -n "$timer" ] && [ "$ended" = "$timer" ]; then
              kill -KILL "${!parts[@]}" 2>/dev/null
              timer=
            elif [ -n "$ended" ]; then
              unset "parts[$ended]"
            fi
          done
          kill -KILL $timer $store 2>/dev/null
          exit "$1"
        }

        main() {
        __SERVER__  if [ "$APP_ROLE" != worker ]; then
            begin 'the boot' php bin/console app:boot
            watch $!

            # HTTP threads start at the container's CPU budget and grow to 10 under load, so up to 10
            # requests wait on the stores at once; the global cap leaves room for the server's own threads
            threads="${APP_CPUS:-2}"
            export FRANKENPHP_CONFIG="num_threads ${threads}
            max_threads 16
            php_ini enable_post_data_reading Off
            worker {
              file ${PWD}/public/index.php
              num ${threads}
              max_threads 10
            }"
            # below the 10 s after which compose kills
            export CADDY_GLOBAL_OPTIONS="admin off
            persist_config off
            grace_period 8s"
            begin 'the HTTP server' frankenphp run --config /etc/frankenphp/Caddyfile
          fi
          [ "$APP_ROLE" = api ] || begin 'the worker' php bin/console app:worker
          watch
        }

        main

        SH, ['__SERVER__' => $server]);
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
        ; a page or a vocabulary of large rows needs more than the default of 128M
        memory_limit = 512M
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
