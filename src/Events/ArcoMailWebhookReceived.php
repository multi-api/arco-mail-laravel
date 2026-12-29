<?php

namespace Multiapi\ArcoMail\Events;

/**
 * A verified webhook delivery, once per delivery id: message.received, send.accepted, send.delivered,
 * send.bounced, send.complained or send.failed. Fired during the request, so listeners should be queued.
 */
class ArcoMailWebhookReceived
{
    /**
     * @param  array<string, mixed>  $data
     */
    public function __construct(
        public readonly string $deliveryId,
        public readonly string $event,
        public readonly array $data,
        public readonly ?string $createdAt,
    ) {}
}
