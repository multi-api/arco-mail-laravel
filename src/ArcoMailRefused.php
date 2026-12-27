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
    ) {
        parent::__construct("Arco Mail refused the request ({$status} {$errorCode}): {$message}", $status);
    }
}
