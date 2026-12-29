<?php

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Multiapi\ArcoMail\ArcoMailRefused;
use Multiapi\ArcoMail\Events\ArcoMailReceived;

beforeEach(fn () => setUpArcoMail());

function receivedEvent(): ArcoMailReceived
{
    return new ArcoMailReceived(MAILBOX, [
        'id' => 'msg-1',
        'folder' => 'custom',
        'folder_id' => 'folder-9',
        'subject' => 'DTE 33',
        'from' => ['name' => 'SII', 'address' => 'dte@sii.cl'],
        'attachments' => [['index' => 2, 'filename' => 'dte.xml', 'content_type' => 'text/xml', 'size_bytes' => 3000]],
    ]);
}

it('carries the message from the feed', function () {
    $event = receivedEvent();

    expect($event->mailboxId)->toBe(MAILBOX)
        ->and($event->messageId)->toBe('msg-1')
        ->and($event->folder)->toBe('custom')
        ->and($event->folderId)->toBe('folder-9')
        ->and($event->subject())->toBe('DTE 33')
        ->and($event->from())->toBe('dte@sii.cl')
        ->and($event->attachments()[0]['filename'])->toBe('dte.xml');
});

it('survives serialization for a queued listener', function () {
    $event = unserialize(serialize(receivedEvent()));

    Http::fake([URL.'/api/v1/mailboxes/*/messages/msg-1/raw' => Http::response("From: dte@sii.cl\r\n\r\nHola")]);

    expect($event->raw())->toBe("From: dte@sii.cl\r\n\r\nHola");
});

it('downloads the raw message and an attachment', function () {
    Http::fake([
        URL.'/api/v1/mailboxes/'.MAILBOX.'/messages/msg-1/raw' => Http::response("From: dte@sii.cl\r\n\r\nHola", 200, ['Content-Type' => 'message/rfc822']),
        URL.'/api/v1/mailboxes/'.MAILBOX.'/messages/msg-1/attachments/2' => Http::response('<DTE/>', 200, ['Content-Type' => 'application/octet-stream']),
    ]);

    $event = receivedEvent();

    expect($event->raw())->toBe("From: dte@sii.cl\r\n\r\nHola")
        ->and($event->attachment(2))->toBe('<DTE/>')
        ->and($event->attachment($event->attachments()[0]))->toBe('<DTE/>');

    $request = Http::recorded()->first()[0];

    expect($request->header('Authorization'))->toBe(['Bearer '.KEY])
        ->and($request->header('Accept'))->toBe(['*/*']);
});

it('marks and unmarks the message as processed', function () {
    Http::fake([URL.'/api/v1/mailboxes/*/messages/msg-1/processed' => fn (Request $request) => Http::response(['data' => [
        'message_id' => 'msg-1', 'processed' => $request->method() === 'POST', 'processed_at' => null,
    ]])]);

    receivedEvent()->markProcessed();
    receivedEvent()->unmarkProcessed();

    expect(Http::recorded()->map(fn (array $pair) => $pair[0]->method().' '.$pair[0]->url())->all())->toBe([
        'POST '.URL.'/api/v1/mailboxes/'.MAILBOX.'/messages/msg-1/processed',
        'DELETE '.URL.'/api/v1/mailboxes/'.MAILBOX.'/messages/msg-1/processed',
    ]);
});

it('throws ArcoMailRefused for a quarantined message, an unknown attachment or a lost one', function (int $status, string $code) {
    Http::fake([URL.'/*' => Http::response(['error' => ['code' => $code, 'message' => 'No.']], $status)]);

    $e = thrownBy(fn () => receivedEvent()->attachment(7));

    expect($e)->toBeInstanceOf(ArcoMailRefused::class)
        ->and($e->status)->toBe($status)
        ->and($e->errorCode)->toBe($code);
})->with([
    [409, 'quarantined'],
    [404, 'not_found'],
    [503, 'unavailable'],
]);
