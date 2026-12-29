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

    // Receiving: which mail fires ArcoMailReceived, and where the package keeps its place.
    'receive' => [

        // Mailbox ids or addresses to read, comma-separated. Empty: every mailbox the key can read.
        'mailboxes' => array_values(array_filter(array_map('trim', explode(',', (string) env('ARCO_MAIL_MAILBOXES', ''))))),

        // Folders whose messages fire no event, as the feed shows them when it is read.
        'skip_folders' => ['sent', 'quarantine'],

        // Messages per feed request, 1 to 100.
        'page_size' => 100,

        // Days to remember that a message fired its event, as a guard if a cursor is ever lost.
        'remember_days' => 30,

        // The database connection of the arco_mail_cursors and arco_mail_messages tables. Null: the default.
        'connection' => env('ARCO_MAIL_DB_CONNECTION'),

        // The queue of the sync jobs a webhook starts. Null: the defaults.
        'queue_connection' => env('ARCO_MAIL_QUEUE_CONNECTION'),
        'queue' => env('ARCO_MAIL_QUEUE'),

    ],

    'webhook' => [

        // Registers POST /{prefix}/webhook.
        'enabled' => (bool) env('ARCO_MAIL_WEBHOOK_ENABLED', true),

        // The webhook secret of the API key, from Arco Mail.
        'secret' => env('ARCO_MAIL_WEBHOOK_SECRET'),

        'prefix' => env('ARCO_MAIL_WEBHOOK_PREFIX', 'arco-mail'),

        // Middleware for the route. It needs no session and no CSRF token: the signature authenticates it.
        'middleware' => [],

        // Seconds a stored message takes to appear in the feed, with a margin. The feed's own delay is about a minute.
        'feed_lag' => 90,

    ],

];
