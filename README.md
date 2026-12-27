# Arco Mail for Laravel

A Laravel mail transport that sends through the Arco Mail API. Mailables, notifications and queued mail work as they
do with any other mailer.

## Install

The package is installed from a local path. In the application's `composer.json`:

```json
"repositories": [{"type": "path", "url": "../arco-mail-laravel"}]
```

```bash
composer require multiapi/arco-mail-laravel:@dev
```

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
