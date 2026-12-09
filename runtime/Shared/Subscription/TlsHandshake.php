<?php

declare(strict_types=1);

namespace App\Shared\Subscription;

/** What a failed TLS handshake says: a refused certificate, version or cipher counts, a peer that went away is an outage. */
final class TlsHandshake
{
    private const CONNECT = 35;
    private const CODES = [self::CONNECT, 53, 54, 58, 59, 60, 64, 66, 77, 80, 82, 83, 90, 91];

    /** The code of OpenSSL in the text of cURL: there is none when the peer went away, or the one of an early end. */
    private const OPENSSL = '/\berror:(?!0A000126)[0-9A-F]{8}\b/';

    private const SECONDS = 5;

    /** @param int $code of cURL */
    public static function refused(int $code, string $text): bool
    {
        return in_array($code, self::CODES, true) && ($code !== self::CONNECT || preg_match(self::OPENSSL, $text) === 1);
    }

    /**
     * Whether a read store that cannot be reached refuses TLS. Its driver has one class and one code for every way a
     * connection fails, so the handshake is made once more with a client that tells.
     */
    public static function ofReadStore(string $url): ?string
    {
        if (preg_match('#^mongodb://(?:[^@/]*@)?([^/?]+)(?:/[^?]*)?(?:\?(.*))?$#', $url, $parts) !== 1) {
            return null;
        }
        parse_str($parts[2] ?? '', $options);
        $options = array_change_key_case($options);
        if (($options['tls'] ?? $options['ssl'] ?? '') !== 'true') {
            return null;
        }
        $loose = ($options['tlsinsecure'] ?? '') === 'true';
        foreach (explode(',', $parts[1]) as $host) {
            $handle = curl_init('https://' . (preg_match('/:\d+$/', $host) === 1 ? $host : $host . ':27017'));
            if ($handle === false) {
                continue;
            }
            curl_setopt_array($handle, array_filter([
                CURLOPT_CONNECT_ONLY => true,
                CURLOPT_TIMEOUT => self::SECONDS,
                CURLOPT_NOSIGNAL => true,
                CURLOPT_SSL_VERIFYPEER => !$loose && ($options['tlsallowinvalidcertificates'] ?? '') !== 'true',
                CURLOPT_SSL_VERIFYHOST => $loose || ($options['tlsallowinvalidhostnames'] ?? '') === 'true' ? 0 : 2,
                CURLOPT_CAINFO => $options['tlscafile'] ?? null,
                CURLOPT_SSLCERT => $options['tlscertificatekeyfile'] ?? null,
            ], static fn (mixed $value): bool => $value !== null));
            curl_exec($handle);
            if (self::refused(curl_errno($handle), curl_error($handle))) {
                return curl_error($handle);
            }
        }

        return null;
    }
}
