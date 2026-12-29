<?php

use Illuminate\Support\Facades\Route;
use Multiapi\ArcoMail\Receiving\WebhookController;

if (config('arco-mail.webhook.enabled')) {
    Route::post(trim((string) config('arco-mail.webhook.prefix'), '/').'/webhook', WebhookController::class)
        ->middleware(config('arco-mail.webhook.middleware', []))
        ->name('arco-mail.webhook');
}
