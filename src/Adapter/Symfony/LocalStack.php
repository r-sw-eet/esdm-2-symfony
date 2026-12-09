<?php

declare(strict_types=1);

namespace Esdm\Generator\Adapter\Symfony;

use Esdm\Generator\Adapter\Common\FrankenPhp;

/** What tells local work from a deployment: the second compose file, and the part of the README about both. */
final class LocalStack
{
    public static function composeOverride(StoreSeam $seam): string
    {
        ['name' => $name, 'local' => $local] = $seam->secret();
        $settings = '';
        foreach (array_diff_assoc($seam->environment($local), $seam->environment('${' . $name . ':-}')) as $key => $value) {
            $settings .= '      ' . $key . ': "' . $value . "\"\n";
        }
        $port = FrankenPhp::PORT;

        return <<<YAML
        # Local work only: `docker compose up` reads this file by itself, `docker compose -f compose.yaml up` does not.
        # It has a known secret for the event store, opens both stores to this machine and switches the domain console
        # on (/_dev/* and CORS, esdm-extensions 1003); never deploy it. `!reset` needs Docker Compose 2.24 or later.
        services:
          {$seam->serviceName()}:
            secrets: !reset []
        {$seam->localService($local)}
          readstore:
            ports:
              - "127.0.0.1:27018:27017"

          api:
            environment:
        {$settings}      DEV_CONSOLE: "true"
            ports: !override
              - "127.0.0.1:8080:{$port}"

          worker:
            environment:
        {$settings}
        YAML;
    }

    public static function deployReadme(StoreSeam $seam): string
    {
        $name = $seam->secret()['name'];
        $form = $name === 'ESDB_API_TOKEN' ? 'at least 32 characters' : 'letters, digits, - and _, since it is part of a URL';

        return <<<MD
        ## Deploy

        `docker compose up` is for local work: it also reads `compose.override.yaml`, which has a known
        `{$name}`, opens the ports of both stores on 127.0.0.1 and switches the domain console on.
        To deploy, name the one file:

        ```sh
        export {$name}=...   # {$form}; or a line in a file .env
        docker compose -f compose.yaml up -d --build
        ```

        - Without `{$name}` compose refuses to start, and with an empty one the stack does not come up.
        - Only the api has a port (8080). Put a proxy with TLS and a login in front of it: the app has neither.
        - MongoDB has no login. It can be reached from the containers of this compose network only, so put
          nothing else in there.
        - On `docker compose stop` the api answers the requests it has before it ends, for up to 8 s, and the worker
          finishes the events it has and saves how far it is.
        - A 503 on a command means that nobody knows whether it is stored. Send a create again with its own id; read
          before you send a change again.
        - Restore both stores from the same moment, or a read store that is older than the event store, never a newer
          one: the worker then ends with exit 78, since it would pass over new events it takes for read. If there is
          only the newer read store, stop api and worker, drop its database `app` and start them: the read models are
          built again from all events. Policies, process managers and outbound calls start at the newest event, so
          nothing is sent twice, but what they had not handled yet, the open process instances and their timers are
          gone, and so are the notes of webhooks that came before.
        - A part of a container that ends or cannot start ends the container, and compose starts it again.
          `GET /health` shows `worker: DEGRADED` when no worker was heard of for 60 s.

        MD;
    }
}
