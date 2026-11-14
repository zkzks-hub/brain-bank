<?php

namespace App\Connector;

/**
 * How the client site signs each request (docs/CONNECTOR.md).
 *
 * The site sends four headers: the connector id, the Unix time, a request id
 * used once (nonce) and the signature, which is the hex HMAC-SHA256 with the
 * secret over:
 *
 *   v1 \n time \n nonce \n METHOD \n /path \n sha256(body)
 */
final class Signature
{
    public const VERSION = 'v1';

    public const HEADER_CONNECTOR = 'X-Brain-Bank-Connector';

    public const HEADER_TIME = 'X-Brain-Bank-Time';

    public const HEADER_NONCE = 'X-Brain-Bank-Nonce';

    public const HEADER_SIGNATURE = 'X-Brain-Bank-Signature';

    /** A request is accepted within this many seconds of the server's clock, either way. */
    public const WINDOW_SECONDS = 300;

    public const NONCE_PATTERN = '/^[A-Za-z0-9_-]{16,64}$/';

    public static function payload(int $time, string $nonce, string $method, string $path, string $body): string
    {
        return implode("\n", [self::VERSION, $time, $nonce, strtoupper($method), '/'.ltrim($path, '/'), hash('sha256', $body)]);
    }

    public static function sign(#[\SensitiveParameter] string $secret, int $time, string $nonce, string $method, string $path, string $body): string
    {
        return hash_hmac('sha256', self::payload($time, $nonce, $method, $path, $body), $secret);
    }

    /**
     * The four headers for a request: what the site's connector sends.
     *
     * @return array<string, string>
     */
    public static function headers(string $publicId, #[\SensitiveParameter] string $secret, string $method, string $path, string $body,
        ?int $time = null, ?string $nonce = null): array
    {
        $time ??= time();
        $nonce ??= bin2hex(random_bytes(16));

        return [
            self::HEADER_CONNECTOR => $publicId,
            self::HEADER_TIME => (string) $time,
            self::HEADER_NONCE => $nonce,
            self::HEADER_SIGNATURE => self::sign($secret, $time, $nonce, $method, $path, $body),
        ];
    }
}
