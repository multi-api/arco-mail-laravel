<?php

namespace Multiapi\ArcoMail\Receiving;

use SensitiveParameter;

/** The Arco-Signature header: t=<unix time>,v1=<hex HMAC-SHA256 of "<t>.<raw body>">. */
class WebhookSignature
{
    /** Seconds a signature's time may be from our clock. */
    public const TOLERANCE = 300;

    public static function verify(string $header, #[SensitiveParameter] string $secret, string $body, ?int $now = null): bool
    {
        if (preg_match('/\At=(\d{1,12}),v1=([0-9a-f]{64})\z/', $header, $m) !== 1
            || abs(($now ?? time()) - (int) $m[1]) > self::TOLERANCE) {
            return false;
        }

        return hash_equals(hash_hmac('sha256', $m[1].'.'.$body, $secret), $m[2]);
    }

    public static function sign(#[SensitiveParameter] string $secret, string $body, int $time): string
    {
        return "t={$time},v1=".hash_hmac('sha256', $time.'.'.$body, $secret);
    }
}
