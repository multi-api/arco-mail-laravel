# Arco Mail for Laravel

Sends and receives mail through the Arco Mail API. Sending is a Laravel mail transport: mailables, notifications and
queued mail work as they do with any other mailer. Receiving fires a Laravel event for each message that reaches your
mailboxes (see [Receiving mail](#receiving-mail)).

## Install

The package lives in the private repository `multi-api/arco-mail-laravel` on GitHub. In the application's
`composer.json`:

```json
"repositories": [{"type": "vcs", "url": "https://github.com/multi-api/arco-mail-laravel.git"}]
```

```bash
composer require multiapi/arco-mail-laravel:^1.0
```

Composer needs read access to the repository wherever it runs, deploy servers and CI included: a GitHub token
(`composer config --global github-oauth.github.com <token>`) or a deploy key with an SSH URL.

To work on the package next to an application, use a path repository instead, `{"type": "path", "url":
"../arco-mail-laravel"}`, and require `@dev`.

In `.env`:

```ini
MAIL_MAILER=arcomail
ARCO_MAIL_KEY=your-api-key
ARCO_MAIL_URL=https://arcomail.app
```

`ARCO_MAIL_URL` is the base URL of your Arco Mail installation. `php artisan vendor:publish --tag=arco-mail-config`
publishes `config/arco-mail.php`. A `timeout` (seconds) on the mailer in `config/mail.php` overrides the package's.

## The From address

The From address must be a mailbox the API key can send from, and a message has exactly one. A `Sender` header, if
you set one, must be that same address. The package looks the mailbox up in the key's list, which it caches for ten
minutes; an address that is missing, or listed without permission to send, is looked up again before it is refused.

## Recipients and Bcc

The message is delivered to the envelope's recipients: To, Cc and Bcc unless you change the envelope. The `Bcc`
header never leaves your application, and a recipient that To and Cc do not name is treated as Bcc.

## Large messages

A message up to `direct_max_bytes` (4 MB) travels in the API request. A larger one, or one the server asks to have
uploaded, is uploaded to a presigned URL and then sent; the API key is not sent to the storage. An installation that
stores mail on its local disk does not take uploads.

## The send id

The id of the send in Arco Mail is on the value `Mail::send()` returns, `$sent->getMessageId()`, and in the
`X-Arco-Send-Id` header of the message in the `MessageSent` event (which is how to read it for queued mail).

## Errors

A failed send throws a `Symfony\Component\Mailer\Exception\TransportException`. When Arco Mail refused the request it
is a `Multiapi\ArcoMail\ArcoMailRefused`, with `status` and `errorCode`, for example `429 user_daily_cap`.

## Queued mail and idempotency

Each send carries the message's `Message-ID` as its `Idempotency-Key`: Arco Mail answers a repeated key with the send
it already has, and does not compare the content.

Laravel builds a new message, with a new `Message-ID`, each time it runs a queued job. **A queue retry is therefore a
new send**, and if the first attempt reached Arco Mail but its answer was lost, the recipient gets the message twice.

To make queued retries exactly-once, set the `Message-ID` yourself, from something that identifies this one message:

```php
use Illuminate\Mail\Mailables\Headers;

public function headers(): Headers
{
    return new Headers(messageId: "invoice-{$this->invoice->id}@acme.com");
}
```

Two different messages must never share a `Message-ID`: the second would not be sent. If the same mailable goes to
several people one by one, include the recipient in it.

## Failover

The mailer works inside Laravel's `failover` mailer, in `config/mail.php`:

```php
'failover' => [
    'transport' => 'failover',
    'mailers' => ['arcomail', 'ses'],
],
```

Mail sent by the fallback does not go through Arco Mail, so it is not in the mailbox's Sent folder. Any transport
error moves on to the next mailer, including a refusal such as a daily limit. A timeout can happen after Arco Mail
accepted the message, and then the fallback sends a second copy.

Laravel also marks a failed transport as dead for the failover mailer's `retry_after` seconds (60 by default). In a
queue worker, **one refusal sends all the following mail through the fallback** for that time: one message with a
`from_mismatch` or a From the key cannot send from is enough. That mail skips Arco Mail's limits and is not in Sent.
If a refusal must be final, do not use `failover`.

## Receiving mail

The package fires `Multiapi\ArcoMail\Events\ArcoMailReceived` once for each new message in the mailboxes it reads.
It finds them in the mailbox's message feed (`GET /api/v1/mailboxes/{mailbox}/messages`), which it reads in two ways:

- **The webhook.** Arco Mail posts `message.received` to your application. The package checks the signature, answers
  at once and queues a job that reads the feed of that mailbox.
- **`php artisan arco-mail:sync`**, on a schedule. It reads the same feed, so a webhook that never arrived loses
  nothing.

Both read from the same saved cursor and record each message that fired its event, so a message fires once, whichever
way finds it first.

### Setup

Publish and run the migration, which adds two tables:

```bash
php artisan vendor:publish --tag=arco-mail-migrations
```

```bash
php artisan migrate
```

In `.env`:

```ini
ARCO_MAIL_KEY=your-api-key
ARCO_MAIL_URL=https://arcomail.app
# The key's webhook secret, from Arco Mail
ARCO_MAIL_WEBHOOK_SECRET=whsec_...
# Optional: mailbox ids or addresses to read, comma-separated. Empty: every mailbox the key can read
ARCO_MAIL_MAILBOXES=dte@acme.com
```

In Arco Mail, set the key's webhook URL to `https://your-app.example/arco-mail/webhook`.

Schedule the sync, in `routes/console.php`:

```php
use Illuminate\Support\Facades\Schedule;

Schedule::command('arco-mail:sync')->everyFiveMinutes()->withoutOverlapping();
```

Run a queue worker: the webhook's jobs, and your listener if it is queued, run there.

The first sync of a mailbox reads it from its first message and fires an event for every message it holds. To start
from now instead, run this once before anything else reads the mailbox:

```bash
php artisan arco-mail:sync --skip-existing
```

### A listener

The event carries the message's entry in the feed (`$event->message`: subject, sender, recipients, folder, labels,
attachments) and downloads what you need. This listener processes the XML attachments of each message and then marks
it as processed:

```php
namespace App\Listeners;

use Illuminate\Contracts\Queue\ShouldQueue;
use Multiapi\ArcoMail\Events\ArcoMailReceived;

class ImportXmlAttachments implements ShouldQueue
{
    public function handle(ArcoMailReceived $event): void
    {
        if (! in_array($event->folder, ['inbox', 'custom'], true)) {
            return;
        }

        foreach ($event->attachments() as $attachment) {
            $isXml = str_ends_with(strtolower($attachment['filename'] ?? ''), '.xml')
                || in_array($attachment['content_type'], ['text/xml', 'application/xml'], true);

            if ($isXml) {
                $xml = $event->attachment($attachment);   // the decoded bytes

                // ... import $xml
            }
        }

        $event->markProcessed();
    }
}
```

Laravel finds the listener by its type hint. Make it `ShouldQueue`: the event is fired by the sync, and a listener that
throws stops the sync of that mailbox until the next run (which then fires that message again). A queued listener's
failures stay in the queue, where `queue:retry` runs them again.

What the event offers:

| | |
|---|---|
| `$event->mailboxId`, `$event->messageId` | the ids in Arco Mail |
| `$event->folder`, `$event->folderId` | `inbox`, `spam`, `trash` or `custom` when the feed was read; `folderId` for `custom` |
| `$event->subject()`, `$event->from()` | the subject and the sender's address |
| `$event->attachments()` | `index`, `filename`, `content_type` (as the sender declared it) and `size_bytes`; never inline parts |
| `$event->raw()` | the whole message as it arrived (`message/rfc822`) |
| `$event->attachment($indexOrEntry)` | the decoded bytes of one attachment |
| `$event->markProcessed()`, `unmarkProcessed()` | the API key's own mark; people reading the mailbox see no change, and the message is not marked as read |

A download that fails throws `Multiapi\ArcoMail\ArcoMailRefused`: `409 quarantined` for a message that carried a
virus, `503 unavailable` to try again later.

### Folders

Messages in `sent` and `quarantine` fire no event by default (`receive.skip_folders` in the configuration); quarantined
messages cannot be downloaded. The folder is the one the message is in when the feed is read, and a message that later
moves does not fire again. `custom` is a folder a person made: keep its id, not its name.

### Timing

A message appears in the feed about one minute after Arco Mail stores it. The webhook's job therefore waits: the
webhooks of a mailbox within the same 30 seconds share one job, which runs 90 seconds (`webhook.feed_lag`) after that
window ends. Expect the event two to three minutes after the mail arrives; without the webhook, at the next sync.

### The webhook

`POST /{prefix}/webhook`, `arco-mail/webhook` by default. The signature is checked against the raw body and a time
within 300 seconds of your clock; a bad one gets `401`. Each delivery id is remembered in the cache for 25 hours, and a
repeat is answered `204` without doing anything again. A delivery whose handling failed (the queue was down, say) gets
`500`, and Arco Mail retries it.

Every verified delivery also fires `Multiapi\ArcoMail\Events\ArcoMailWebhookReceived` with its `deliveryId`, `event`,
`data` and `createdAt`, including the `send.*` events of mail you sent. It is fired during the request: make its
listeners queued.

The route uses no middleware group, so it needs no session or CSRF token. Its settings:

| `.env` | Configuration | Default |
|---|---|---|
| `ARCO_MAIL_WEBHOOK_ENABLED` | `webhook.enabled` | `true`; `false` registers no route (the sync still works) |
| `ARCO_MAIL_WEBHOOK_SECRET` | `webhook.secret` | none; the route answers `500` without it |
| `ARCO_MAIL_WEBHOOK_PREFIX` | `webhook.prefix` | `arco-mail` |
| | `webhook.middleware` | `[]` |
| | `webhook.feed_lag` | `90` seconds |

### Where the package keeps its place

The feed's cursor of each mailbox is in the `arco_mail_cursors` table, and each message that fired its event in
`arco_mail_messages`, kept for 30 days (`receive.remember_days`) and pruned by the sync. They are in the database, not
the cache, because losing them would replay a mailbox from its first message: clearing or evicting the cache must
not do that. A page read twice, after a failure, fires nothing again for the messages it already fired.

| `.env` | Configuration | Default |
|---|---|---|
| `ARCO_MAIL_MAILBOXES` | `receive.mailboxes` | every mailbox the key can read |
| `ARCO_MAIL_DB_CONNECTION` | `receive.connection` | the default connection |
| `ARCO_MAIL_QUEUE_CONNECTION`, `ARCO_MAIL_QUEUE` | `receive.queue_connection`, `receive.queue` | the defaults |
| | `receive.skip_folders` | `['sent', 'quarantine']` |
| | `receive.page_size` | `100` |

The cache must support locks (Redis, database, file or array): a sync takes one per mailbox, and a second sync of the
same mailbox is skipped while it runs.

### Errors and limits

The API allows 600 requests a minute per key. A sync that is refused (a `429`, a mailbox the key may no longer read)
reports it, keeps its cursor, goes on with the other mailboxes and exits with a failure; the next run starts again from
the same cursor. The webhook's job is retried after the `Retry-After` of a `429` or after a `503`.
