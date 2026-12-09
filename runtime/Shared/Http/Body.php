<?php

declare(strict_types=1);

namespace App\Shared\Http;

use App\Shared\Errors;
use Symfony\Component\HttpFoundation\Request;

/** The body of a command or a webhook, counted while it is read, so its stated length changes nothing. */
final class Body
{
    public const MAX_BODY_BYTES = 1_048_576;

    /**
     * @throws InvalidInput for a body in an encoding such as gzip, which is never unpacked
     * @throws BodyTooLarge at the first byte above the limit
     */
    public static function read(Request $request): string
    {
        if (!in_array(strtolower(trim(implode(',', $request->headers->all('content-encoding')))), ['', 'identity'], true)) {
            throw Errors::invalidBody();
        }
        $body = stream_get_contents($request->getContent(true), self::MAX_BODY_BYTES + 1);

        return strlen((string) $body) > self::MAX_BODY_BYTES ? throw Errors::bodyTooLarge() : (string) $body;
    }
}
