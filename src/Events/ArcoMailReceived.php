<?php

namespace Multiapi\ArcoMail\Events;

use Illuminate\Container\Container;
use Multiapi\ArcoMail\ArcoMailClient;

/**
 * A message new to the feed of one of the mailboxes being read. Fired once per mailbox and message.
 *
 * It holds the message's entry in the feed and no client, so a queued listener can take it as it is.
 */
class ArcoMailReceived
{
    public readonly string $messageId;

    /** inbox, spam, trash or custom (sent and quarantine are skipped unless configured), when the feed was read. */
    public readonly ?string $folder;

    /** The id of a folder a person made, when $folder is custom. */
    public readonly ?string $folderId;

    /**
     * @param  array<string, mixed>  $message  the message's entry in the feed (GET /api/v1/mailboxes/{mailbox}/messages)
     */
    public function __construct(
        public readonly string $mailboxId,
        public readonly array $message,
    ) {
        $this->messageId = $message['id'];
        $this->folder = $message['folder'] ?? null;
        $this->folderId = $message['folder_id'] ?? null;
    }

    public function subject(): ?string
    {
        return $this->message['subject'] ?? null;
    }

    /** The sender's address. */
    public function from(): ?string
    {
        return $this->message['from']['address'] ?? null;
    }

    /**
     * Attachments, without inline parts. content_type is what the sender declared.
     *
     * @return list<array{index: int, filename: string|null, content_type: string|null, size_bytes: int}>
     */
    public function attachments(): array
    {
        return array_values($this->message['attachments'] ?? []);
    }

    /** The message as it arrived (message/rfc822). */
    public function raw(): string
    {
        return $this->client()->raw($this->mailboxId, $this->messageId);
    }

    /** The decoded bytes of an attachment, by its index or its entry from attachments(). */
    public function attachment(int|array $attachment): string
    {
        $index = is_array($attachment) ? $attachment['index'] : $attachment;

        return $this->client()->attachment($this->mailboxId, $this->messageId, $index);
    }

    /** Marks the message as processed for the API key. People reading the mailbox see no change. */
    public function markProcessed(): void
    {
        $this->client()->markProcessed($this->mailboxId, $this->messageId);
    }

    public function unmarkProcessed(): void
    {
        $this->client()->unmarkProcessed($this->mailboxId, $this->messageId);
    }

    private function client(): ArcoMailClient
    {
        return Container::getInstance()->make(ArcoMailClient::class);
    }
}
