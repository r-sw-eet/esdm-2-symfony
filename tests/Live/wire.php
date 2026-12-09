<?php

// Servers of a test that answer, break and hold connections on purpose. Each runs in a process of its own.

declare(strict_types=1);

namespace Kit;

/** The answer of EventSourcingDB to a token it accepts. */
const VERIFIED = '{"type":"event","data":{"type":"io.eventsourcingdb.api.token-verified","data":{}}}';

/** The last line of a finite answer of EventSourcingDB. */
const END = '{"type":"end","data":{}}' . "\n";

/** The body of an answer 200 in which EventSourcingDB refuses the call. */
function refusal(string $code): string
{
    return json_encode(['type' => 'error', 'data' => ['code' => 'https://docs.eventsourcingdb.io/errors/' . $code, 'description' => 'refused', 'details' => new \stdClass()]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n" . END;
}

/**
 * An HTTP server whose answers the test gives. Each request runs in a process of its own, so what an answer changes is
 * told through files (`note`, `nth`); `asked()` lists the requests.
 *
 * @param \Closure(Wire, array{method: string, path: string, headers: array<string, string>, body: string}): void $answer
 * @return string its URL
 */
function standIn(\Closure $answer, int $port = 0): string
{
    $server = stream_socket_server('tcp://127.0.0.1:' . $port) ?: throw new \RuntimeException('no port');
    $url = 'http://' . stream_socket_get_name($server, false);
    beside(static function () use ($server, $answer): void {
        pcntl_signal(SIGCHLD, SIG_IGN);
        while (true) {
            $socket = @stream_socket_accept($server, 3600);
            if ($socket === false) {
                continue;
            }
            if (fork() !== 0) {
                // the connection ends only when no process holds it
                fclose($socket);
                continue;
            }
            fclose($server);
            $head = '';
            while (!str_contains($head, "\r\n\r\n")) {
                $part = fread($socket, 8192);
                if ($part === false || $part === '') {
                    return;
                }
                $head .= $part;
                if ($head[0] === "\x16") {
                    // a TLS greeting on this plain port
                    fwrite($socket, "HTTP/1.1 400 Bad Request\r\nconnection: close\r\n\r\n");

                    return;
                }
            }
            [$head, $body] = explode("\r\n\r\n", $head, 2);
            $lines = explode("\r\n", $head);
            [$method, $path] = explode(' ', (string) array_shift($lines));
            $headers = [];
            foreach ($lines as $line) {
                [$name, $value] = explode(':', $line, 2);
                $headers[strtolower($name)] = trim($value);
            }
            while (strlen($body) < (int) ($headers['content-length'] ?? 0)) {
                $body .= fread($socket, 8192);
            }
            $asked = ['method' => $method, 'path' => $path, 'headers' => $headers, 'body' => $body];
            file_put_contents(notes() . '.asked', json_encode($asked, JSON_THROW_ON_ERROR) . "\n", FILE_APPEND);
            $answer(new Wire($socket), $asked);

            return;
        }
    });

    return $url;
}

/**
 * A read of a stand-in store whose events come on the stream alone: a page is empty, but the store knows its newest
 * event and the one at an id, which a feed asks for before it goes on.
 *
 * @param array{path: string, body: string} $asked
 * @param list<array{type: string, data: array<string, mixed>}> $stored
 */
function answerRead(Wire $wire, array $asked, array $stored): void
{
    $options = json_decode($asked['body'], true)['options'] ?? [];
    $at = ($options['lowerBound'] ?? null) === ($options['upperBound'] ?? null) ? $options['lowerBound']['id'] ?? null : null;
    $found = ($options['order'] ?? '') === 'antichronological' ? array_reverse($stored) : array_filter($stored, static fn (array $e): bool => $e['data']['id'] === $at);
    $wire->send(200, implode('', array_map(static fn (array $e): string => json_encode($e, JSON_THROW_ON_ERROR) . "\n", $found)) . END);
}

/** @return list<array{method: string, path: string, headers: array<string, string>, body: string}> */
function asked(): array
{
    return array_map(static fn (string $line): array => json_decode($line, true, 512, JSON_THROW_ON_ERROR), is_file(notes() . '.asked') ? file(notes() . '.asked', FILE_IGNORE_NEW_LINES) : []);
}

final class Wire
{
    /** @param resource $socket */
    public function __construct(private $socket)
    {
    }

    /** @param string|array<string, mixed> $body @param array<string, string> $headers */
    public function send(int $status, string|array $body, array $headers = []): void
    {
        $body = is_string($body) ? $body : json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $head = 'HTTP/1.1 ' . $status . " X\r\n";
        foreach ($headers + ['content-length' => (string) strlen($body), 'connection' => 'close'] as $name => $value) {
            $head .= $name . ': ' . $value . "\r\n";
        }
        $this->write($head . "\r\n" . $body);
        fclose($this->socket);
    }

    /** The head of an answer whose lines follow one by one. */
    public function open(): void
    {
        $this->write("HTTP/1.1 200 OK\r\ntransfer-encoding: chunked\r\n\r\n");
    }

    /** @param array<string, mixed> $value */
    public function line(array $value): void
    {
        $part = json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n";
        $this->write(dechex(strlen($part)) . "\r\n" . $part . "\r\n");
    }

    public function write(string $bytes): void
    {
        @fwrite($this->socket, $bytes);
    }

    public function reset(): void
    {
        reset_($this->socket);
    }

    public function hold(): never
    {
        while (true) {
            sleep(3600);
        }
    }
}

/**
 * A TCP proxy before a real store that breaks connections on purpose. The test steers it through a file, so it holds
 * for every process of the app.
 */
final class Proxy
{
    private readonly string $file;
    public readonly string $url;

    /** @param string $target the URL of the store */
    public function __construct(string $target)
    {
        static $count = 0;
        $this->file = notes() . '.proxy' . ++$count;
        $at = parse_url($target);
        $server = stream_socket_server('tcp://127.0.0.1:0') ?: throw new \RuntimeException('no port');
        $this->url = str_replace($at['host'] . ':' . $at['port'], (string) stream_socket_get_name($server, false), $target);
        $this->steer(['down' => false, 'frozen' => false, 'armed' => null, 'cut' => 0, 'row' => 0]);
        beside(fn () => $this->serve($server, $at['host'] . ':' . $at['port']));
    }

    /** The next connection on which `$from` sends `$text` breaks there, and the text does not pass; with `freeze` all stand still until `thaw`. */
    public function arm(string $text, string $how = 'reset', string $from = 'client'): void
    {
        $this->change(['armed' => [$text, $how, $from, $this->hits()]]);
    }

    /** Every open connection is reset, and all stand still once a new one sends `$text`. */
    public function cutAndFreezeAt(string $text): void
    {
        $this->change(['cut' => hrtime(true), 'silentOnly' => false, 'armed' => [$text, 'freeze', 'client', $this->hits()]]);
    }

    /** The next PostgreSQL answer with more rows than this passes up to the end of that row, then the connection closes. */
    public function breakAfterRow(int $row): void
    {
        $this->change(['row' => $row, 'before' => $this->hits()]);
    }

    /** Connections stay open and no byte passes until `thaw`. */
    public function freeze(): void
    {
        $this->change(['frozen' => true]);
    }

    public function thaw(): void
    {
        $this->change(['frozen' => false]);
    }

    /** The connections that are open now stay open and pass no byte any more, while new ones work. */
    public function mute(): void
    {
        $this->change(['muted' => hrtime(true)]);
    }

    /** New connections go to another store. */
    public function aim(string $target): void
    {
        $at = parse_url($target);
        $this->change(['target' => $at['host'] . ':' . $at['port']]);
    }

    /** Every open connection is reset. */
    public function cut(): void
    {
        $this->change(['cut' => hrtime(true), 'silentOnly' => false]);
    }

    /** The connections that `mute` silenced are reset, the others go on. */
    public function cutSilent(): void
    {
        $this->change(['cut' => hrtime(true), 'silentOnly' => true]);
    }

    /** The store is out of reach until `restore`. */
    public function sever(): void
    {
        $this->change(['down' => true, 'cut' => hrtime(true), 'silentOnly' => false]);
    }

    public function restore(): void
    {
        $this->change(['down' => false]);
    }

    public function hits(): int
    {
        return is_file($this->file . '.hits') ? (int) filesize($this->file . '.hits') : 0;
    }

    /** Connections taken so far. */
    public function taken(): int
    {
        return is_file($this->file . '.taken') ? (int) filesize($this->file . '.taken') : 0;
    }

    /** @return list<array{0: string, 1: string}> who sent what, once `watch` was called */
    public function seen(): array
    {
        return array_map(static fn (string $line): array => [$line[0] === 'c' ? 'client' : 'store', base64_decode(substr($line, 1))], is_file($this->file . '.seen') ? file($this->file . '.seen', FILE_IGNORE_NEW_LINES) : []);
    }

    public function watch(): void
    {
        $this->change(['watch' => true]);
        @unlink($this->file . '.seen');
    }

    /** @param array<string, mixed> $with */
    private function change(array $with): void
    {
        $this->steer($with + json_decode((string) file_get_contents($this->file), true));
        // the proxy looks at the file before each chunk and at least every 10 ms
        usleep(30_000);
        clearstatcache();
    }

    /** @param array<string, mixed> $state */
    private function steer(array $state): void
    {
        file_put_contents($this->file . '.new', json_encode($state, JSON_THROW_ON_ERROR));
        rename($this->file . '.new', $this->file);
    }

    /** @param resource $server */
    private function serve($server, string $target): void
    {
        /** @var array<int, array{client: resource, store: resource}> $pairs */
        $pairs = [];
        $cut = $muted = 0;
        $held = [];
        $end = static function (int $n, string $how) use (&$pairs): void {
            $how === 'reset' ? reset_($pairs[$n]['client']) : fclose($pairs[$n]['client']);
            fclose($pairs[$n]['store']);
            unset($pairs[$n]);
        };
        while (true) {
            $state = json_decode((string) file_get_contents($this->file), true);
            if ($state['cut'] !== $cut) {
                $cut = $state['cut'];
                foreach (($state['silentOnly'] ?? false) ? array_keys(array_filter($pairs, static fn (array $pair): bool => isset($pair['silent']))) : array_keys($pairs) as $n) {
                    $end($n, 'reset');
                }
            }
            if (($state['muted'] ?? 0) !== $muted) {
                $muted = $state['muted'];
                $pairs = array_map(static fn (array $pair): array => ['silent' => true] + $pair, $pairs);
            }
            foreach ($state['frozen'] ? [] : $held as [$to, $chunk]) {
                self::pass($to, $chunk);
            }
            $held = $state['frozen'] ? $held : [];
            $read = [$server];
            foreach ($state['frozen'] ? [] : $pairs as $pair) {
                if (isset($pair['silent'])) {
                    continue;
                }
                array_push($read, $pair['client'], $pair['store']);
            }
            $write = $except = null;
            if ((int) @stream_select($read, $write, $except, 0, 10_000) === 0) {
                continue;
            }
            $state = json_decode((string) file_get_contents($this->file), true);
            if (in_array($server, $read, true) && ($client = @stream_socket_accept($server, 0)) !== false) {
                file_put_contents($this->file . '.taken', '.', FILE_APPEND);
                $store = $state['down'] ? false : @stream_socket_client('tcp://' . ($state['target'] ?? $target), $errno, $error, 5);
                if ($store === false) {
                    reset_($client);
                } else {
                    stream_set_blocking($client, false);
                    $pairs[] = ['client' => $client, 'store' => $store];
                }
            }
            if ($state['frozen'] || $state['cut'] !== $cut || ($state['muted'] ?? 0) !== $muted) {
                continue;
            }
            foreach ($pairs as $n => $pair) {
                foreach (['client' => 'store', 'store' => 'client'] as $from => $to) {
                    if (!isset($pairs[$n]) || !in_array($pair[$from], $read, true)) {
                        continue;
                    }
                    $chunk = @fread($pair[$from], 65_536);
                    if ($chunk === '' || $chunk === false) {
                        $end($n, 'close');
                        continue;
                    }
                    if ($state['watch'] ?? false) {
                        file_put_contents($this->file . '.seen', $from[0] . base64_encode($chunk) . "\n", FILE_APPEND);
                    }
                    $how = null;
                    if ($state['armed'] !== null && $state['armed'][2] === $from && $state['armed'][3] === $this->hits() && str_contains($chunk, $state['armed'][0])) {
                        $how = $state['armed'][1];
                        if ($how === 'freeze') {
                            $held[] = [$pair[$to], $chunk];
                            file_put_contents($this->file . '.hits', '.', FILE_APPEND);
                            $this->steer(['frozen' => true, 'armed' => null] + $state);
                            break 2;
                        }
                        $chunk = '';
                    } elseif ($from === 'store' && $state['row'] > 0 && $state['before'] === $this->hits() && ($row = self::endOfRow($chunk, $state['row'])) > 0) {
                        $how = 'close';
                        $chunk = substr($chunk, 0, $row);
                    }
                    self::pass($pair[$to], $chunk);
                    if ($how !== null) {
                        file_put_contents($this->file . '.hits', '.', FILE_APPEND);
                        clearstatcache();
                        $end($n, $how);
                    }
                }
            }
        }
    }

    /** @param resource $to */
    private static function pass($to, string $chunk): void
    {
        stream_set_blocking($to, true);
        for ($at = 0; $at < strlen($chunk) && ($done = @fwrite($to, substr($chunk, $at))) !== false; $at += $done) {
        }
    }

    /** Where row `$n` of a PostgreSQL answer ends in the chunk, 0 when the chunk has no row after it. */
    private static function endOfRow(string $chunk, int $n): int
    {
        $seen = $end = 0;
        for ($at = 0; $at + 5 <= strlen($chunk); $at += 1 + $length) {
            $length = unpack('N', $chunk, $at + 1)[1];
            if ($chunk[$at] !== 'D') {
                continue;
            }
            if ($seen === $n) {
                return $end;
            }
            $seen++;
            $end = $at + 1 + $length;
        }

        return 0;
    }
}

/** A port nobody listens on. */
function freePort(): int
{
    $server = stream_socket_server('tcp://127.0.0.1:0');
    $name = (string) stream_socket_get_name($server, false);
    fclose($server);

    return (int) substr((string) strrchr($name, ':'), 1);
}

/** @param resource $socket closes it with a reset in place of an orderly end */
function reset_($socket): void
{
    socket_set_option(socket_import_stream($socket), SOL_SOCKET, SO_LINGER, ['l_onoff' => 1, 'l_linger' => 0]);
    fclose($socket);
}

/** Runs `$do` in a process that ends with this one. */
function beside(\Closure $do): int
{
    $parent = posix_getpid();
    $pid = fork();
    if ($pid > 0) {
        register_shutdown_function(static function () use ($pid, $parent): void {
            if (posix_getpid() === $parent) {
                posix_kill($pid, SIGKILL);
            }
        });

        return $pid;
    }
    try {
        $do();
    } catch (\Throwable $e) {
        fwrite(STDERR, $e . "\n");
    }
    posix_kill(posix_getpid(), SIGKILL);
    exit(1);
}
