<?php

use Illuminate\Http\Client\Request;
use Illuminate\Mail\Mailables\Headers;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;

beforeEach(fn () => setUpArcoMail());

class InvoiceMail extends TestMail
{
    public function headers(): Headers
    {
        return new Headers(messageId: 'invoice-42@acme.com');
    }
}

it('works with Mail::queue', function () {
    config(['queue.default' => 'sync']);
    fakeApi();

    Mail::to('a@x.com')->queue(new TestMail);

    expect(requestsTo('POST'))->toHaveCount(1);
});

it('keeps the Idempotency-Key of a mailable that sets its Message-ID', function () {
    fakeApi();

    Mail::to('a@x.com')->send(new InvoiceMail);
    $this->travel(1)->minutes();
    Mail::to('a@x.com')->send(new InvoiceMail);

    $keys = array_map(fn (Request $request) => $request->header('Idempotency-Key'), array_values(requestsTo('POST')));

    expect($keys)->toBe([['invoice-42@acme.com'], ['invoice-42@acme.com']]);
});

it('gives each build its own Idempotency-Key without one', function () {
    fakeApi();

    Mail::to('a@x.com')->send(new TestMail);
    Mail::to('a@x.com')->send(new TestMail);

    [$first, $second] = array_values(requestsTo('POST'));

    expect($first->header('Idempotency-Key'))->not->toBe($second->header('Idempotency-Key'));
});

it('lets Laravel\'s failover mailer take over', function () {
    config([
        'mail.default' => 'failover',
        'mail.mailers.array' => ['transport' => 'array'],
        'mail.mailers.failover' => ['transport' => 'failover', 'mailers' => ['arcomail', 'array']],
    ]);
    fakeApi(Http::response(['error' => ['code' => 'busy', 'message' => 'Try again.']], 503));
    // The failover mailer builds its own transports: hand it one the test can read.
    $fallback = new ArrayTransport;
    Mail::extend('array', fn () => $fallback);

    Mail::to('a@x.com')->send(new TestMail);

    expect(requestsTo('POST'))->toHaveCount(1)
        ->and($fallback->messages())->toHaveCount(1);
});
