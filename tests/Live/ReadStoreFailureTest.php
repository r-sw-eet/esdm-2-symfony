<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Live;

use PHPUnit\Framework\Attributes\DataProvider;

/** What the driver of MongoDB says about a lost connection, and where it says too little (blueprint, failure kinds). */
final class ReadStoreFailureTest extends LiveTestCase
{
    /** The driver wraps the failure of a write in one that has neither a code nor a label. */
    #[DataProvider('targets')]
    public function testAWriteThatLosesItsConnectionIsAnOutage(string $target): void
    {
        $got = self::inApp($target, <<<'PHP'
        failMongo(['insert'], 1, ['closeConnection' => true, 'appName' => 'kit' . posix_getpid()]);
        try {
            database()->selectCollection('c')->insertOne(['a' => 1]);
        } catch (Throwable $e) {
            return [$e::class, Failure::classify($e)->value];
        }
        PHP);
        self::assertSame(['MongoDB\Driver\Exception\BulkWriteException', 'transient'], $got);
    }

    /** The driver has one class and one code for a refused certificate and a server that is away. */
    #[DataProvider('targets')]
    public function testARefusedCertificateCounts(string $target): void
    {
        $got = self::inApp($target, <<<'PHP'
        $server = static function (bool $tls): int {
            $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
            openssl_x509_export(openssl_csr_sign(openssl_csr_new(['commonName' => '127.0.0.1'], $key), null, $key, 1), $certificate);
            openssl_pkey_export($key, $private);
            file_put_contents(__DIR__ . '/cert.pem', $certificate . $private);
            $socket = stream_socket_server(($tls ? 'tls' : 'tcp') . '://127.0.0.1:0', context: stream_context_create(['ssl' => ['local_cert' => __DIR__ . '/cert.pem']]));
            if (Kit\fork() === 0) {
                pcntl_alarm(20);
                while (true) {
                    $c = @stream_socket_accept($socket, 20);
                    is_resource($c) && fclose($c);
                }
            }
            return (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
        };
        $kind = static function (int $port): string {
            putenv('MONGO_URL=mongodb://127.0.0.1:' . $port . '/?tls=true');
            try {
                iterator_to_array((new MongoDB\Client(getenv('MONGO_URL'), ['serverSelectionTimeoutMS' => 500]))->selectDatabase('x')->listCollectionNames());
            } catch (Throwable $e) {
                return Failure::classify($e)->value;
            }
            return 'none';
        };
        return [$kind($server(true)), $kind($server(false)), $kind(1)];
        PHP);
        self::assertSame(['fatal', 'transient', 'transient'], $got);
    }
}
