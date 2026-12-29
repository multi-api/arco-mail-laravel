<?php

use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Multiapi\ArcoMail\Events\ArcoMailWebhookReceived;
use Multiapi\ArcoMail\Receiving\SyncMailbox;
use Multiapi\ArcoMail\Receiving\WebhookSignature;

beforeEach(function () {
    setUpArcoMail();
    Bus::fake();
    Event::fake([ArcoMailWebhookReceived::class]);
});

function received(string $id = 'delivery-1', string $mailbox = MAILBOX): array
{
    return [
        'id' => $id,
        'event' => 'message.received',
        'created_at' => '2026-12-28T10:00:00Z',
        'data' => ['mailbox_id' => $mailbox, 'message_id' => 'message-1', 'folder' => 'inbox', 'folder_id' => null],
    ];
}

function deliver(array|string $payload, ?string $signature = null, string $path = '/arco-mail/webhook')
{
    $body = is_string($payload) ? $payload : json_encode($payload);

    return test()->call('POST', $path, server: [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_USER_AGENT' => 'ArcoMail-Webhooks/1',
        'HTTP_ARCO_SIGNATURE' => $signature ?? WebhookSignature::sign('whsec_test', $body, now()->getTimestamp()),
    ], content: $body);
}

it('matches the test vector of the webhook documentation', function () {
    $header = 't=1767225600,v1=6d204545ff126a339c00513d93603299c984074ce1331c3537c3f6c976b49019';

    expect(WebhookSignature::sign('whsec_test', '{"a":1}', 1767225600))->toBe($header)
        ->and(WebhookSignature::verify($header, 'whsec_test', '{"a":1}', 1767225600))->toBeTrue()
        ->and(WebhookSignature::verify($header, 'whsec_test', '{"a":1}', 1767225600 + 300))->toBeTrue()
        ->and(WebhookSignature::verify($header, 'whsec_test', '{"a":1}', 1767225600 + 301))->toBeFalse()
        ->and(WebhookSignature::verify($header, 'whsec_test', '{"a":1}', 1767225600 - 301))->toBeFalse()
        ->and(WebhookSignature::verify($header, 'whsec_other', '{"a":1}', 1767225600))->toBeFalse()
        ->and(WebhookSignature::verify($header, 'whsec_test', '{"a": 1}', 1767225600))->toBeFalse()
        ->and(WebhookSignature::verify(strtoupper($header), 'whsec_test', '{"a":1}', 1767225600))->toBeFalse()
        ->and(WebhookSignature::verify('', 'whsec_test', '{"a":1}', 1767225600))->toBeFalse();
});

it('takes a signed message.received and starts a sync once the message can be listed', function () {
    $this->travelTo(Carbon\Carbon::createFromTimestamp(1767225610));

    deliver(received())->assertNoContent();

    Event::assertDispatched(ArcoMailWebhookReceived::class, fn (ArcoMailWebhookReceived $event) => $event->deliveryId === 'delivery-1'
        && $event->event === 'message.received'
        && $event->data['message_id'] === 'message-1'
        && $event->createdAt === '2026-12-28T10:00:00Z');

    // The window 1767225600-1767225629 is listed by 1767225630 + 90.
    Bus::assertDispatched(SyncMailbox::class, fn (SyncMailbox $job) => $job->mailboxId === MAILBOX
        && $job->window === 58907520
        && $job->delay === 110);
});

it('verifies the raw body, not its parsed JSON', function () {
    $body = '{"id":"delivery-1","event":"message.received","data":{"mailbox_id":"m"}}';
    $signature = WebhookSignature::sign('whsec_test', $body, now()->getTimestamp());

    deliver(str_replace('":"', '": "', $body), $signature)->assertStatus(401);
    deliver($body, $signature)->assertNoContent();
});

it('refuses a missing, wrong or stale signature', function (string $secret, int $skew) {
    $body = json_encode(received());

    deliver($body, $secret === '' ? '' : WebhookSignature::sign($secret, $body, now()->getTimestamp() + $skew))->assertStatus(401);

    Event::assertNotDispatched(ArcoMailWebhookReceived::class);
    Bus::assertNothingDispatched();
})->with([
    'missing' => ['', 0],
    'other secret' => ['whsec_other', 0],
    'too old' => ['whsec_test', -301],
    'from the future' => ['whsec_test', 301],
]);

it('ignores a delivery it already took', function () {
    deliver(received())->assertNoContent();
    deliver(received())->assertNoContent();
    deliver(received('delivery-2'))->assertNoContent();

    Event::assertDispatchedTimes(ArcoMailWebhookReceived::class, 2);
});

it('answers 500 and takes the retry of a delivery whose handling failed', function () {
    $calls = 0;
    Event::swap(Event::getFacadeRoot()->dispatcher);
    Event::listen(ArcoMailWebhookReceived::class, function () use (&$calls) {
        if (++$calls === 1) {
            throw new RuntimeException('Down.');
        }
    });

    deliver(received())->assertStatus(500);
    deliver(received())->assertNoContent();
    deliver(received())->assertNoContent();

    expect($calls)->toBe(2);
    Bus::assertDispatchedTimes(SyncMailbox::class, 1);
});

it('passes send events on without starting a sync', function () {
    deliver([
        'id' => 'delivery-9',
        'event' => 'send.bounced',
        'created_at' => '2026-12-28T10:00:00Z',
        'data' => ['send_id' => 's', 'mailbox_id' => MAILBOX, 'recipient' => 'a@x.com', 'status' => 'bounced', 'detail' => null, 'occurred_at' => '2026-12-28T10:00:00Z'],
    ])->assertNoContent();

    Event::assertDispatched(ArcoMailWebhookReceived::class, fn ($event) => $event->event === 'send.bounced');
    Bus::assertNothingDispatched();
});

it('refuses a signed body it cannot read', function () {
    deliver('{"event":"message.received"}')->assertStatus(400);
    deliver('not json')->assertStatus(400);
});

it('fails loudly without a secret', function () {
    config(['arco-mail.webhook.secret' => null]);

    deliver(received())->assertStatus(500);
    Event::assertNotDispatched(ArcoMailWebhookReceived::class);
});

/** Loads the package's routes file again with the given configuration. */
function reloadWebhookRoute(array $config): void
{
    config($config);
    require __DIR__.'/../../routes/webhook.php';
}

it('takes its prefix and middleware from the configuration', function () {
    reloadWebhookRoute(['arco-mail.webhook.prefix' => '/hooks/arco/', 'arco-mail.webhook.middleware' => ['throttle:60,1']]);
    $route = Route::getRoutes()->getRoutesByMethod()['POST']['hooks/arco/webhook'];

    expect($route->getName())->toBe('arco-mail.webhook')
        ->and($route->gatherMiddleware())->toBe(['throttle:60,1']);

    deliver(received(), path: '/hooks/arco/webhook')->assertNoContent();
});

it('registers no route when disabled', function () {
    $count = Route::getRoutes()->count();

    reloadWebhookRoute(['arco-mail.webhook.enabled' => false]);

    expect(Route::getRoutes()->count())->toBe($count);
});
