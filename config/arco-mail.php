<?php

return [

    // The API key that sends, created in Arco Mail.
    'key' => env('ARCO_MAIL_KEY'),

    // The base URL of the Arco Mail installation.
    'url' => env('ARCO_MAIL_URL', 'https://arcomail.app'),

    // Seconds to wait for an API request.
    'timeout' => 60,

    // Larger messages are uploaded to a presigned URL instead of sent in the request body.
    'direct_max_bytes' => 4_000_000,

    // Seconds to remember which mailbox a sender address belongs to.
    'mailbox_cache_seconds' => 600,

];
