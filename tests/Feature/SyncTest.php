<?php

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Multiapi\ArcoMail\Events\ArcoMailReceived;
use Multiapi\ArcoMail\Receiving\Inbox;
use Multiapi\ArcoMail\Receiving\SyncMailbox;

beforeEach(function () {
    setUpArcoMail();
    config(['arco-mail.receive.mailboxes' => [MAILBOX]]);
    Event::fake([ArcoMailReceived::class]);
});

function item(string $id, string $folder = 'inbox'): array
{
    return [
        'id' => $id, 'folder' => $folder, 'folder_id' => null, 'folder_name' => null, 'labels' => [],
        'received_at' => '2026-12-27T11:00:00Z', 'from' => ['name' => 'SII', 'address' => 'dte@sii.cl'],
        'to' => ['facturas@acme.com'], 'cc' => [], 'subject' => "DTE {$id}", 'message_id_header' => "<{$id}@sii.cl>",
        'size_bytes' => 4000, 'processed' => false, 'processed_at' => null,
        'attachments' => [['index' => 2, 'filename' => 'dte.xml', 'content_type' => 'text/xml', 'size_bytes' => 3000]],
    ];
}

function page(array $ids, ?string $cursor, bool $hasMore = false): array
{
    return ['items' => array_map(fn ($id) => is_array($id) ? $id : item($id), $ids), 'next_cursor' => $cursor, 'has_more' => $hasMore];
}

/** Answers the feed by the cursor it is asked from. */
function fakeFeed(array $pagesByCursor): void
{
    Http::fake([URL.'/api/v1/mailboxes/'.MAILBOX.'/messages*' => function (Request $request) use ($pagesByCursor) {
        $after = $request->data()['after'] ?? '';

        return Http::response($pagesByCursor[$after] ?? page([], $after === '' ? null : $after));
    }]);
}

function feedRequests(): array
{
    return Http::recorded(fn (Request $request) => str_contains($request->url(), '/messages'))
        ->map(fn (array $pair) => $pair[0]->data()['after'] ?? null)
        ->values()
        ->all();
}

function firedIds(): array
{
    return Event::dispatched(ArcoMailReceived::class)->map(fn (array $args) => $args[0]->messageId)->values()->all();
}

it('reads the feed page by page and keeps the cursor', function () {
    fakeFeed([
        '' => page(['m1', 'm2'], 'c1', true),
        'c1' => page(['m3'], 'c2'),
    ]);

    $this->artisan('arco-mail:sync')->expectsOutputToContain('3 new')->assertSuccessful();

    expect(firedIds())->toBe(['m1', 'm2', 'm3'])
        ->and(feedRequests())->toBe([null, 'c1'])
        ->and(DB::table('arco_mail_cursors')->value('cursor'))->toBe('c2');

    $first = Http::recorded()->first()[0];

    expect($first->url())->toStartWith(URL.'/api/v1/mailboxes/'.MAILBOX.'/messages?')
        ->and($first->data())->toEqual(['limit' => 100])
        ->and($first->header('Authorization'))->toBe(['Bearer '.KEY]);
});

it('starts the next run from the saved cursor and fires nothing twice', function () {
    fakeFeed([
        '' => page(['m1'], 'c1'),
        'c1' => page(['m2'], 'c2'),
    ]);

    $this->artisan('arco-mail:sync')->assertSuccessful();
    $this->artisan('arco-mail:sync')->assertSuccessful();
    $this->artisan('arco-mail:sync')->assertSuccessful();

    expect(firedIds())->toBe(['m1', 'm2'])
        ->and(feedRequests())->toBe([null, 'c1', 'c2']);
});

it('fires nothing again for a page read twice, even with the cursor lost', function () {
    fakeFeed(['' => page(['m1', 'm2'], 'c1')]);

    $this->artisan('arco-mail:sync')->assertSuccessful();
    DB::table('arco_mail_cursors')->delete();
    $this->artisan('arco-mail:sync')->expectsOutputToContain('0 new')->assertSuccessful();

    expect(firedIds())->toBe(['m1', 'm2']);
});

it('keeps no cursor while the feed is empty', function () {
    fakeFeed([]);

    $this->artisan('arco-mail:sync')->assertSuccessful();

    expect(DB::table('arco_mail_cursors')->count())->toBe(0);
});

it('fires a message whose listener failed on the next run, and the rest once', function () {
    fakeFeed([
        '' => page(['m1'], 'c1', true),
        'c1' => page(['m2', 'm3'], 'c2'),
    ]);

    Event::swap(Event::getFacadeRoot()->dispatcher);
    $handled = [];
    $failOnce = true;
    Event::listen(ArcoMailReceived::class, function (ArcoMailReceived $event) use (&$handled, &$failOnce) {
        if ($event->messageId === 'm3' && $failOnce) {
            $failOnce = false;

            throw new RuntimeException('Listener failed.');
        }

        $handled[] = $event->messageId;
    });

    expect(fn () => $this->artisan('arco-mail:sync')->run())->toThrow(RuntimeException::class, 'Listener failed.');
    expect(DB::table('arco_mail_cursors')->value('cursor'))->toBe('c1');

    $this->artisan('arco-mail:sync')->assertSuccessful();

    expect($handled)->toBe(['m1', 'm2', 'm3'])
        ->and(DB::table('arco_mail_cursors')->value('cursor'))->toBe('c2');
});

it('skips the configured folders', function () {
    fakeFeed(['' => page([item('m1', 'sent'), item('m2', 'quarantine'), item('m3', 'custom'), item('m4', 'spam')], 'c1')]);

    $this->artisan('arco-mail:sync')->assertSuccessful();

    expect(firedIds())->toBe(['m3', 'm4']);
});

it('moves the cursor to the end without firing with --skip-existing', function () {
    fakeFeed([
        '' => page(['m1'], 'c1', true),
        'c1' => page(['m2'], 'c2'),
        'c2' => page(['m3'], 'c3'),
    ]);

    $this->artisan('arco-mail:sync --skip-existing')->assertSuccessful();

    expect(firedIds())->toBe([])
        ->and(DB::table('arco_mail_cursors')->value('cursor'))->toBe('c2');

    $this->artisan('arco-mail:sync')->assertSuccessful();

    expect(firedIds())->toBe(['m3']);
});

it('reads every mailbox the key can read when none is configured', function () {
    config(['arco-mail.receive.mailboxes' => []]);
    Http::fake([
        URL.'/api/v1/mailboxes' => Http::response(['data' => [
            ['id' => MAILBOX, 'address' => 'facturas@acme.com', 'can_read' => true, 'can_send' => true],
            ['id' => 'send-only', 'address' => 'envios@acme.com', 'can_read' => false, 'can_send' => true],
        ]]),
        URL.'/api/v1/mailboxes/*/messages*' => Http::response(page(['m1'], 'c1')),
    ]);

    $this->artisan('arco-mail:sync')->assertSuccessful();

    expect(DB::table('arco_mail_cursors')->pluck('mailbox_id')->all())->toBe([MAILBOX]);
});

it('takes mailboxes by address', function () {
    config(['arco-mail.receive.mailboxes' => ['Facturas@Acme.com', 'other-id']]);
    Http::fake([URL.'/api/v1/mailboxes' => Http::response(['data' => [
        ['id' => MAILBOX, 'address' => 'facturas@acme.com', 'can_read' => true, 'can_send' => false],
    ]])]);

    expect(app(Inbox::class)->mailboxIds())->toBe([MAILBOX, 'other-id']);

    config(['arco-mail.receive.mailboxes' => ['nadie@acme.com']]);

    expect(fn () => app(Inbox::class)->mailboxIds())->toThrow(RuntimeException::class, 'cannot read the mailbox nadie@acme.com');
});

it('reports a refusal, keeps the cursor and goes on with the next mailbox', function () {
    config(['arco-mail.receive.mailboxes' => ['gone', MAILBOX]]);
    Http::fake([
        URL.'/api/v1/mailboxes/gone/messages*' => Http::response(['error' => ['code' => 'not_found', 'message' => 'Not found.']], 404),
        URL.'/api/v1/mailboxes/'.MAILBOX.'/messages*' => Http::sequence()
            ->push(page(['m1'], 'c1', true))
            ->push(['error' => ['code' => 'rate_limited', 'message' => 'Too many requests.']], 429, ['Retry-After' => '12']),
    ]);

    $this->artisan('arco-mail:sync')
        ->expectsOutputToContain('gone: Arco Mail refused the request (404 not_found)')
        ->expectsOutputToContain('(429 rate_limited)')
        ->assertFailed();

    expect(firedIds())->toBe(['m1'])
        ->and(DB::table('arco_mail_cursors')->pluck('cursor', 'mailbox_id')->all())->toBe([MAILBOX => 'c1']);
});

it('refuses a feed it cannot read', function (array $answer) {
    Http::fake([URL.'/api/v1/mailboxes/*/messages*' => Http::response($answer)]);

    $this->artisan('arco-mail:sync')->expectsOutputToContain('unreadable answer')->assertFailed();
})->with([
    'no items' => [['next_cursor' => null, 'has_more' => false]],
    'an item without id' => [['items' => [['folder' => 'inbox']], 'next_cursor' => 'c', 'has_more' => false]],
    'a cursor that is not a string' => [['items' => [], 'next_cursor' => 5, 'has_more' => false]],
]);

it('skips a mailbox another sync is reading', function () {
    fakeFeed(['' => page(['m1'], 'c1')]);
    $lock = cache()->lock('arco-mail:sync:'.MAILBOX, 600);
    $lock->get();

    $this->artisan('arco-mail:sync')->expectsOutputToContain('another sync')->assertSuccessful();
    $lock->release();

    expect(firedIds())->toBe([]);
});

it('forgets fired messages after remember_days', function () {
    fakeFeed(['' => page(['m1'], 'c1')]);
    $this->artisan('arco-mail:sync')->assertSuccessful();

    $this->travel(31)->days();
    fakeFeed([]);
    $this->artisan('arco-mail:sync')->assertSuccessful();

    expect(DB::table('arco_mail_messages')->count())->toBe(0);
});

it('syncs from the job a webhook starts, for a mailbox being read', function () {
    fakeFeed(['' => page(['m1'], 'c1')]);

    (new SyncMailbox('not-read', 1))->handle(app(Inbox::class));
    (new SyncMailbox(MAILBOX, 1))->handle(app(Inbox::class));

    expect(firedIds())->toBe(['m1'])
        ->and(feedRequests())->toBe([null]);
});

it('releases the job to retry after a rate limit', function () {
    Http::fake([URL.'/api/v1/mailboxes/*/messages*' => Http::response(
        ['error' => ['code' => 'rate_limited', 'message' => 'Too many requests.']], 429, ['Retry-After' => '12'],
    )]);

    $job = (new SyncMailbox(MAILBOX, 1))->withFakeQueueInteractions();
    $job->handle(app(Inbox::class));

    $job->assertReleased(12);
});

it('runs the job a webhook starts on the queue', function () {
    config(['queue.default' => 'sync']);
    fakeFeed(['' => page(['m1'], 'c1')]);

    SyncMailbox::after(MAILBOX, 0);

    expect(firedIds())->toBe(['m1']);
});
