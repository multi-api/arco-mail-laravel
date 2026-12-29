<?php

namespace Multiapi\ArcoMail\Receiving;

use Illuminate\Contracts\Cache\Repository;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Multiapi\ArcoMail\Events\ArcoMailWebhookReceived;
use RuntimeException;
use Throwable;

/**
 * Takes Arco Mail's webhook deliveries. It answers at once and leaves the work to queued jobs and listeners:
 * Arco Mail gives up on an attempt after 10 seconds.
 */
class WebhookController
{
    /** Hours to remember a delivery id: Arco Mail stops retrying a delivery 24 hours after it was queued. */
    private const REMEMBER_HOURS = 25;

    public function __invoke(Request $request, Repository $cache, Dispatcher $events): Response
    {
        $secret = (string) config('arco-mail.webhook.secret');

        if ($secret === '') {
            throw new RuntimeException('The Arco Mail webhook needs its secret: set ARCO_MAIL_WEBHOOK_SECRET.');
        }

        $body = $request->getContent();

        if (! WebhookSignature::verify((string) $request->header('Arco-Signature'), $secret, $body, now()->getTimestamp())) {
            return response('Invalid signature.', 401);
        }

        $delivery = json_decode($body, true);

        if (! is_array($delivery) || ! is_string($delivery['id'] ?? null) || ! is_string($delivery['event'] ?? null)
            || ! is_array($delivery['data'] ?? null)) {
            return response('Unreadable delivery.', 400);
        }

        // Delivery is at least once.
        $seen = 'arco-mail:delivery:'.hash('sha256', $delivery['id']);

        if (! $cache->add($seen, true, now()->addHours(self::REMEMBER_HOURS))) {
            return response()->noContent();
        }

        try {
            $events->dispatch(new ArcoMailWebhookReceived(
                $delivery['id'],
                $delivery['event'],
                $delivery['data'],
                is_string($delivery['created_at'] ?? null) ? $delivery['created_at'] : null,
            ));

            $mailboxId = $delivery['data']['mailbox_id'] ?? null;

            if ($delivery['event'] === 'message.received' && is_string($mailboxId)) {
                SyncMailbox::after($mailboxId, (int) config('arco-mail.webhook.feed_lag'));
            }
        } catch (Throwable $e) {
            // Failed: Arco Mail retries the delivery, and the retry must not be taken for a duplicate.
            $cache->forget($seen);

            throw $e;
        }

        return response()->noContent();
    }
}
