<?php

use GuzzleHttp\Psr7\Response as Psr7Response;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Multiapi\ArcoMail\ArcoMailClient;
use Multiapi\ArcoMail\ArcoMailRefused;
use Multiapi\ArcoMail\ArcoMailTransport;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\RawMessage;

beforeEach(fn () => setUpArcoMail());

it('is the default mailer with MAIL_MAILER=arcomail', function () {
    $transport = Mail::mailer()->getSymfonyTransport();

    expect($transport)->toBeInstanceOf(ArcoMailTransport::class)
        ->and((string) $transport)->toBe('arcomail');
});

it('sends a mailable through the API', function () {
    fakeApi();
    Event::fake([MessageSent::class]);

    $sent = Mail::to('a@x.com')->cc('b@y.com')->bcc('c@z.com')->send(new TestMail);

    Http::assertSentCount(2);
    [$lookup] = array_values(requestsTo('GET'));
    [$post] = array_values(requestsTo('POST'));
    $raw = part($post, 'message')[0];

    expect($lookup->url())->toBe(URL.'/api/v1/mailboxes')
        ->and($post->url())->toBe(URL.'/api/v1/mailboxes/'.MAILBOX.'/messages')
        ->and($post->isMultipart())->toBeTrue()
        ->and($post->header('Authorization'))->toBe(['Bearer '.KEY])
        ->and($post->header('Accept'))->toBe(['application/json'])
        ->and(array_column(part($post, 'recipients[]'), 'contents'))->toEqualCanonicalizing(['a@x.com', 'b@y.com', 'c@z.com'])
        ->and($raw['filename'])->toBe('message.eml')
        ->and($raw['headers']['Content-Type'])->toBe('message/rfc822')
        ->and($raw['contents'])->toContain('Subject: Factura de diciembre')->not->toContain('Bcc:');

    preg_match('/^Message-ID: <([^>]+)>/mi', $raw['contents'], $matches);

    expect($post->header('Idempotency-Key'))->toBe([$matches[1]])
        ->and($sent->getMessageId())->toBe('send-1');

    Event::assertDispatched(
        MessageSent::class,
        fn (MessageSent $event) => $event->message->getHeaders()->get('X-Arco-Send-Id')?->getBodyAsString() === 'send-1',
    );
});

it('passes raw MIME through unchanged, keyed by its Message-ID', function () {
    fakeApi();
    $mime = "From: Facturas <Facturas@Acme.com>\r\nTo: a@x.com\r\nBcc: c@z.com\r\nMessage-ID:\r\n <abc@acme.com>\r\n\r\nHola\r\n";

    Mail::mailer()->getSymfonyTransport()->send(
        new RawMessage($mime),
        new Envelope(new Address('Facturas@Acme.com'), [new Address('a@x.com'), new Address('c@z.com')]),
    );

    [$post] = array_values(requestsTo('POST'));

    expect(part($post, 'message')[0]['contents'])->toBe($mime)
        ->and($post->header('Idempotency-Key'))->toBe(['abc@acme.com']);
});

it('derives a stable key from a raw message without a Message-ID', function () {
    fakeApi();
    $mime = "From: facturas@acme.com\r\nTo: a@x.com\r\n\r\nMessage-ID: <body@acme.com>\r\n";
    $envelope = new Envelope(new Address('facturas@acme.com'), [new Address('a@x.com')]);

    foreach ([1, 2] as $attempt) {
        Mail::mailer()->getSymfonyTransport()->send(new RawMessage($mime), $envelope);
    }

    $keys = array_map(fn (Request $request) => $request->header('Idempotency-Key')[0], array_values(requestsTo('POST')));

    expect($keys)->toBe([hash('sha256', $mime), hash('sha256', $mime)]);
});

it('looks the mailbox list up once for two sends', function () {
    fakeApi();

    Mail::to('a@x.com')->send(new TestMail);
    Mail::to('a@x.com')->send(new TestMail('Facturas@ACME.com'));

    expect(requestsTo('GET'))->toHaveCount(1)
        ->and(requestsTo('POST'))->toHaveCount(2)
        ->and(cache()->has('arco-mail:mailboxes:'.hash('sha256', KEY)))->toBeTrue();
});

it('refetches the list once for an unknown address', function () {
    fakeApi();
    Mail::to('a@x.com')->send(new TestMail);

    expect(fn () => Mail::to('a@x.com')->send(new TestMail('nadie@acme.com')))
        ->toThrow(TransportException::class, 'nadie@acme.com')
        ->and(requestsTo('GET'))->toHaveCount(2);
});

it('finds a mailbox added after the list was cached', function () {
    Http::fake([
        URL.'/api/v1/mailboxes' => Http::response(['data' => [['id' => MAILBOX, 'address' => 'facturas@acme.com', 'can_send' => true]]]),
        URL.'/api/v1/mailboxes/*/messages' => Http::response(['id' => 'send-1', 'message_id' => 'x@acme.com'], 201),
    ]);
    cache()->put('arco-mail:mailboxes:'.hash('sha256', KEY), [], 600);

    Mail::to('a@x.com')->send(new TestMail);
    Mail::to('a@x.com')->send(new TestMail);

    expect(requestsTo('GET'))->toHaveCount(1);
});

it('refuses a From the key cannot send from', function () {
    fakeApi();

    expect(fn () => Mail::to('a@x.com')->send(new TestMail('lectura@acme.com')))
        ->toThrow(TransportException::class, 'lectura@acme.com')
        ->and(requestsTo('POST'))->toBeEmpty();
});

it('turns an API refusal into a transport exception', function () {
    fakeApi(Http::response(['error' => ['code' => 'user_daily_cap', 'message' => 'Daily limit reached.']], 429));

    $e = thrownBy(fn () => Mail::to('a@x.com')->send(new TestMail));

    expect($e)->toBeInstanceOf(ArcoMailRefused::class)
        ->and($e)->toBeInstanceOf(TransportException::class)
        ->and($e->status)->toBe(429)
        ->and($e->errorCode)->toBe('user_daily_cap')
        ->and($e->getMessage())->toContain('user_daily_cap', 'Daily limit reached.');
});

it('refuses an answer that is not the API', function (int $status, string $body) {
    fakeApi(Http::response($body, $status));

    expect(fn () => Mail::to('a@x.com')->send(new TestMail))->toThrow(TransportException::class, (string) $status);
})->with([
    'a proxy error page' => [502, '<html>Bad gateway</html>'],
    'a redirect' => [302, ''],
    'a page that answers 200' => [200, '<html>Welcome</html>'],
]);

it('never puts the key in an exception', function (Closure $send) {
    fakeApi($send);

    $e = thrownBy(fn () => Mail::to('a@x.com')->send(new TestMail));

    expect($e)->toBeInstanceOf(TransportException::class)
        ->and((string) $e)->not->toContain(KEY)
        ->and($e->getPrevious())->toBeNull();
})->with([
    'a connection error' => [fn () => fn () => throw new ConnectionException('Could not connect with '.KEY)],
    'a refusal that echoes it' => [fn () => Http::response(['error' => ['code' => 'unauthenticated', 'message' => 'Bad key '.KEY]], 401)],
]);

it('sends an uploaded message by its upload id', function () {
    fakeApi();

    $answer = (new ArcoMailClient(app(Factory::class), URL, KEY, 5))
        ->sendUpload(MAILBOX, 'upload-1', ['a@x.com'], 'abc@acme.com');

    [$post] = array_values(requestsTo('POST'));

    expect($answer['id'])->toBe('send-1')
        ->and($post->isJson())->toBeTrue()
        ->and($post->data())->toBe(['upload_id' => 'upload-1', 'recipients' => ['a@x.com']])
        ->and($post->header('Idempotency-Key'))->toBe(['abc@acme.com'])
        ->and($post->header('Authorization'))->toBe(['Bearer '.KEY]);
});

it('refetches once before refusing a mailbox cached as not sendable', function () {
    fakeApi();
    cache()->put('arco-mail:mailboxes:'.hash('sha256', KEY), [
        ['id' => MAILBOX, 'address' => 'facturas@acme.com', 'can_send' => false],
    ], 600);

    Mail::to('a@x.com')->send(new TestMail);

    expect(requestsTo('GET'))->toHaveCount(1)
        ->and(requestsTo('POST'))->toHaveCount(1);
});

it('turns a request exception into a transport exception without the key or body', function () {
    fakeApi(fn () => throw new RequestException(new Response(new Psr7Response(500, [], 'secret-body '.KEY))));

    $e = thrownBy(fn () => Mail::to('a@x.com')->send(new TestMail));

    expect($e)->toBeInstanceOf(TransportException::class)
        ->and((string) $e)->toContain('500')->not->toContain(KEY)->not->toContain('secret-body')
        ->and($e->getPrevious())->toBeNull();
});

it('calls a mailbox list that is not a list unreadable', function (mixed $data) {
    Http::fake([URL.'/api/v1/mailboxes' => Http::response(['data' => $data])]);

    expect(fn () => Mail::to('a@x.com')->send(new TestMail))
        ->toThrow(TransportException::class, 'unreadable answer');
})->with(['a string' => ['nope'], 'null' => [null]]);

it('looks the mailbox up again when the cached one is not found, with the same Idempotency-Key', function () {
    fakeApi(Http::sequence()
        ->push(['error' => ['code' => 'not_found', 'message' => 'Not found.']], 404)
        ->push(['id' => 'send-1', 'message_id' => 'x@acme.com'], 201));
    cache()->put('arco-mail:mailboxes:'.hash('sha256', KEY), [
        ['id' => 'gone', 'address' => 'facturas@acme.com', 'can_send' => true],
    ], 600);

    $sent = Mail::to('a@x.com')->send(new TestMail);

    [$first, $second] = array_values(requestsTo('POST'));

    expect($sent->getMessageId())->toBe('send-1')
        ->and(requestsTo('GET'))->toHaveCount(1)
        ->and($first->url())->toBe(URL.'/api/v1/mailboxes/gone/messages')
        ->and($second->url())->toBe(URL.'/api/v1/mailboxes/'.MAILBOX.'/messages')
        ->and($second->header('Idempotency-Key'))->toBe($first->header('Idempotency-Key'));
});

it('retries a not found mailbox only once', function () {
    fakeApi(Http::response(['error' => ['code' => 'not_found', 'message' => 'Not found.']], 404));

    expect(fn () => Mail::to('a@x.com')->send(new TestMail))->toThrow(ArcoMailRefused::class, 'not_found')
        ->and(requestsTo('POST'))->toHaveCount(2);
});
