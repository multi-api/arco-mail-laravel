<?php

namespace Multiapi\ArcoMail;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\PendingRequest;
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
        return $this->call(fn (PendingRequest $request) => $request->get('api/v1/mailboxes'), ['data'])['data'];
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

        try {
            $response = $send($request);
        } catch (ConnectionException $e) {
            // Not chained: the previous exception holds the request, and with it the key.
            throw new TransportException('Could not reach Arco Mail: '.$this->redact($e->getMessage()));
        }

        $body = $response->json();

        if (! $response->successful()) {
            throw new ArcoMailRefused(
                $response->status(),
                $this->redact((string) (data_get($body, 'error.code') ?? 'http_error')),
                $this->redact((string) (data_get($body, 'error.message') ?? $response->reason())),
            );
        }

        if (! is_array($body) || array_diff($expected, array_keys($body)) !== []) {
            throw new TransportException("Arco Mail gave an unreadable answer ({$response->status()}): check ARCO_MAIL_URL.");
        }

        return $body;
    }

    private function redact(string $text): string
    {
        return str_replace($this->key, '[key]', $text);
    }
}
