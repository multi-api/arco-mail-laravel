<?php

namespace Multiapi\ArcoMail;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use SensitiveParameter;
use Symfony\Component\Mailer\Exception\TransportException;

class ArcoMailClient
{
    public function __construct(
        private readonly Factory $http,
        private readonly string $url,
        #[SensitiveParameter] private readonly string $key,
        private readonly int $timeout,
    ) {}

    /** Tells one key's cached data from another's without holding the key. */
    public function keyHash(): string
    {
        return hash('sha256', $this->key);
    }

    /** @return list<array{id: string, address: string, can_send: bool}> */
    public function mailboxes(): array
    {
        $data = $this->call(fn (PendingRequest $request) => $request->get('api/v1/mailboxes'), ['data'])['data'];

        return is_array($data) ? $data : throw $this->unreadable(200);
    }

    /**
     * @param  list<string>  $recipients
     * @return array{id: string, message_id: string}
     */
    public function send(string $mailboxId, string $raw, array $recipients, string $idempotencyKey): array
    {
        return $this->call(fn (PendingRequest $request) => $request
            ->withHeader('Idempotency-Key', $idempotencyKey)
            ->attach('message', $raw, 'message.eml', ['Content-Type' => 'message/rfc822'])
            ->post($this->messagesPath($mailboxId), array_map(
                fn (string $recipient) => ['name' => 'recipients[]', 'contents' => $recipient],
                $recipients,
            )), ['id', 'message_id']);
    }

    /**
     * Sends a message already uploaded to Arco Mail.
     *
     * @param  list<string>  $recipients
     * @return array{id: string, message_id: string}
     */
    public function sendUpload(string $mailboxId, string $uploadId, array $recipients, string $idempotencyKey): array
    {
        return $this->call(fn (PendingRequest $request) => $request
            ->withHeader('Idempotency-Key', $idempotencyKey)
            ->post($this->messagesPath($mailboxId), [
                'upload_id' => $uploadId,
                'recipients' => $recipients,
            ]), ['id', 'message_id']);
    }

    /**
     * Uploads a message too large for the request body to the presigned form Arco Mail gives.
     *
     * @return string the upload id to send it by
     */
    public function upload(string $raw): string
    {
        $upload = $this->call(
            fn (PendingRequest $request) => $request->post('api/v1/uploads', ['size' => strlen($raw)]),
            ['id', 'url', 'fields'],
        );

        if (! is_string($upload['id']) || ! is_string($upload['url']) || ! is_array($upload['fields'])) {
            throw $this->unreadable(201);
        }

        $fields = [];

        foreach ($upload['fields'] as $name => $value) {
            $fields[] = ['name' => $name, 'contents' => $value];
        }

        // A request of its own: the storage never gets the API key. It ignores whatever follows the file.
        $response = $this->attempt(fn () => $this->http
            ->timeout($this->timeout)
            ->withoutRedirecting()
            ->attach('file', $raw, 'message.eml')
            ->post($upload['url'], $fields), 'Could not upload the message for Arco Mail');

        if (! $response->successful()) {
            throw new TransportException("Could not upload the message for Arco Mail (HTTP {$response->status()}).");
        }

        return $upload['id'];
    }

    private function messagesPath(string $mailboxId): string
    {
        return 'api/v1/mailboxes/'.rawurlencode($mailboxId).'/messages';
    }

    /**
     * @param  callable(PendingRequest): Response  $send
     * @param  list<string>  $expected  the fields a successful answer must have
     * @return array<string, mixed>
     */
    private function call(callable $send, array $expected): array
    {
        // A redirect is an error: following one would turn a send into a GET.
        $request = $this->http->baseUrl($this->url)
            ->withToken($this->key)
            ->acceptJson()
            ->timeout($this->timeout)
            ->withoutRedirecting();

        $response = $this->attempt(fn () => $send($request), 'Could not reach Arco Mail');

        $body = $response->json();

        if (! $response->successful()) {
            throw new ArcoMailRefused(
                $response->status(),
                $this->redact((string) (data_get($body, 'error.code') ?? 'http_error')),
                $this->redact((string) (data_get($body, 'error.message') ?? $response->reason())),
            );
        }

        if (! is_array($body) || array_diff($expected, array_keys($body)) !== []) {
            throw $this->unreadable($response->status());
        }

        return $body;
    }

    /**
     * Neither exception is chained: each holds the request or the answer, and with them the key or the body.
     *
     * @param  callable(): Response  $send
     */
    private function attempt(callable $send, string $failure): Response
    {
        try {
            return $send();
        } catch (ConnectionException $e) {
            throw new TransportException("{$failure}: ".$this->redact($e->getMessage()));
        } catch (RequestException $e) {
            throw new TransportException("{$failure} (HTTP {$e->response->status()}).");
        }
    }

    private function unreadable(int $status): TransportException
    {
        return new TransportException("Arco Mail gave an unreadable answer ({$status}): check ARCO_MAIL_URL.");
    }

    private function redact(string $text): string
    {
        return str_replace($this->key, '[key]', $text);
    }
}
