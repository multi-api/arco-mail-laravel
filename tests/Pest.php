<?php

use Illuminate\Http\Client\Request;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Facades\Http;
use Multiapi\ArcoMail\Tests\TestCase;

pest()->extend(TestCase::class)->in('Feature');

const KEY = 'test-key-not-real';
const URL = 'https://mail.example.test';
const MAILBOX = '0b6f1c2e-0000-4000-8000-000000000001';

class TestMail extends Mailable
{
    public function __construct(public string $sender = 'facturas@acme.com') {}

    public function build(): static
    {
        return $this->from($this->sender)->subject('Factura de diciembre')->html('<p>Hola</p>');
    }
}

function setUpArcoMail(): void
{
    config([
        'arco-mail.key' => KEY,
        'arco-mail.url' => URL.'/',
        'cache.default' => 'array',
        'mail.default' => 'arcomail',
    ]);

    Http::preventStrayRequests();
}

function fakeApi(mixed $send = null, ?array $mailboxes = null): void
{
    Http::fake([
        URL.'/api/v1/mailboxes' => Http::response(['data' => $mailboxes ?? [
            ['id' => MAILBOX, 'address' => 'facturas@acme.com', 'can_read' => true, 'can_send' => true],
            ['id' => 'read-only', 'address' => 'lectura@acme.com', 'can_read' => true, 'can_send' => false],
        ]]),
        URL.'/api/v1/mailboxes/*/messages' => $send ?? Http::response(
            ['id' => 'send-1', 'mailbox_id' => MAILBOX, 'status' => 'queued', 'message_id' => 'x@acme.com'], 201,
        ),
    ]);
}

function requestsTo(string $method): array
{
    return Http::recorded(fn (Request $request) => $request->method() === $method)
        ->map(fn (array $pair) => $pair[0])
        ->all();
}

function part(Request $request, string $name): array
{
    return array_values(array_filter($request->data(), fn (array $part) => $part['name'] === $name));
}

function thrownBy(Closure $callback): Throwable
{
    try {
        $callback();
    } catch (Throwable $e) {
        return $e;
    }

    throw new RuntimeException('Nothing was thrown.');
}
