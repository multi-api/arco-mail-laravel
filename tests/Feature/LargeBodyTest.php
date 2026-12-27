<?php

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Multiapi\ArcoMail\ArcoMailRefused;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\RawMessage;

const S3 = 'https://bucket.s3.example.test/';

beforeEach(fn () => setUpArcoMail());

function fakeUploadApi(mixed $send = null, mixed $s3 = null): void
{
    Http::fake([
        URL.'/api/v1/uploads' => Http::response([
            'id' => 'upload-1',
            'method' => 'POST',
            'url' => S3,
            'fields' => ['key' => 'uploads/upload-1', 'Content-Type' => 'message/rfc822', 'Policy' => 'p'],
        ], 201),
        S3 => $s3 ?? Http::response('', 204),
    ]);

    fakeApi($send);
}

function requestTo(string $url): Request
{
    $requests = Http::recorded(fn (Request $request) => $request->url() === $url)->values();

    expect($requests)->toHaveCount(1);

    return $requests[0][0];
}

function messagesUrl(): string
{
    return URL.'/api/v1/mailboxes/'.MAILBOX.'/messages';
}

it('uploads a body over the direct limit', function () {
    config(['arco-mail.direct_max_bytes' => 100]);
    fakeUploadApi();

    $sent = Mail::to('a@x.com')->bcc('c@z.com')->send(new TestMail);

    $upload = requestTo(URL.'/api/v1/uploads');
    $s3 = requestTo(S3);
    $send = requestTo(messagesUrl());
    $names = array_column($s3->data(), 'name');
    $file = part($s3, 'file')[0];

    expect($sent->getMessageId())->toBe('send-1')
        ->and($upload->header('Authorization'))->toBe(['Bearer '.KEY])
        ->and($upload->data())->toBe(['size' => strlen($file['contents'])])
        ->and($s3->method())->toBe('POST')
        ->and($s3->hasHeader('Authorization'))->toBeFalse()
        ->and($names)->toBe(['key', 'Content-Type', 'Policy', 'file'])
        ->and(part($s3, 'key')[0]['contents'])->toBe('uploads/upload-1')
        ->and($file['contents'])->toContain('Subject: Factura de diciembre')->not->toContain('Bcc:')
        ->and($send->isJson())->toBeTrue()
        ->and(array_keys($send->data()))->toBe(['upload_id', 'recipients'])
        ->and($send['upload_id'])->toBe('upload-1')
        ->and($send['recipients'])->toEqualCanonicalizing(['a@x.com', 'c@z.com']);
});

it('sends a body at the direct limit in the request', function () {
    fakeUploadApi();
    $mime = "From: facturas@acme.com\r\nTo: a@x.com\r\n\r\nHola\r\n";
    config(['arco-mail.direct_max_bytes' => strlen($mime)]);

    Mail::mailer()->getSymfonyTransport()->send(
        new RawMessage($mime),
        new Envelope(new Address('facturas@acme.com'), [new Address('a@x.com')]),
    );

    expect(requestTo(messagesUrl())->isMultipart())->toBeTrue();
    Http::assertNotSent(fn (Request $request) => $request->url() === S3);
});

it('falls back to the upload after a 413 use_upload', function () {
    fakeUploadApi(Http::sequence()
        ->push(['error' => ['code' => 'use_upload', 'message' => 'Upload it.']], 413)
        ->push(['id' => 'send-1', 'message_id' => 'x@acme.com'], 201));

    $sent = Mail::to('a@x.com')->send(new TestMail);

    [$lookup, $direct, $upload, $s3, $send] = Http::recorded()->map(fn (array $pair) => $pair[0])->all();

    expect($sent->getMessageId())->toBe('send-1')
        ->and($direct->isMultipart())->toBeTrue()
        ->and($upload->url())->toBe(URL.'/api/v1/uploads')
        ->and($s3->url())->toBe(S3)
        ->and($send['upload_id'])->toBe('upload-1')
        ->and($send->header('Idempotency-Key'))->toBe($direct->header('Idempotency-Key'));
});

it('does not upload after another refusal', function () {
    fakeUploadApi(Http::response(['error' => ['code' => 'too_large', 'message' => 'Too large.']], 413));

    expect(fn () => Mail::to('a@x.com')->send(new TestMail))->toThrow(ArcoMailRefused::class, 'too_large')
        ->and(requestsTo('POST'))->toHaveCount(1);
});

it('stops when the upload fails, without the key or the answer in the exception', function (Closure $s3) {
    config(['arco-mail.direct_max_bytes' => 100]);
    fakeUploadApi(s3: $s3());

    $e = thrownBy(fn () => Mail::to('a@x.com')->send(new TestMail));

    expect($e)->toBeInstanceOf(TransportException::class)
        ->and((string) $e)->not->toContain(KEY)->not->toContain('AccessDenied')
        ->and($e->getPrevious())->toBeNull();
    Http::assertNotSent(fn (Request $request) => $request->url() === messagesUrl());
})->with([
    'a refusal' => [fn () => Http::response('<Error>AccessDenied</Error>', 403)],
    'a connection error' => [fn () => fn () => throw new ConnectionException('Could not connect with '.KEY)],
]);

it('calls an upload answer without a form unreadable', function () {
    config(['arco-mail.direct_max_bytes' => 100]);
    Http::fake([URL.'/api/v1/uploads' => Http::response(['id' => 'upload-1', 'url' => S3, 'fields' => 'no'], 201)]);
    fakeApi();

    expect(fn () => Mail::to('a@x.com')->send(new TestMail))
        ->toThrow(TransportException::class, 'unreadable answer');
});
