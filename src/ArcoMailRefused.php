<?php

namespace Multiapi\ArcoMail;

use Symfony\Component\Mailer\Exception\TransportException;

/** Arco Mail answered a request with something other than success. */
class ArcoMailRefused extends TransportException
{
    public function __construct(
        public readonly int $status,
        public readonly string $errorCode,
        string $message,
        /** Seconds to wait, from the Retry-After header of a 429. */
        public readonly ?int $retryAfter = null,
    ) {
        parent::__construct("Arco Mail refused the request ({$status} {$errorCode}): {$message}", $status);
    }
}
