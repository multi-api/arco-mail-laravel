<?php

namespace Multiapi\ArcoMail;

use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Message;

class ArcoMailTransport extends AbstractTransport
{
    public function __construct(
        private readonly ArcoMailClient $client,
        private readonly MailboxDirectory $mailboxes,
        private readonly int $directMaxBytes,
    ) {
        parent::__construct();
    }

    public function __toString(): string
    {
        return 'arcomail';
    }

    protected function doSend(SentMessage $message): void
    {
        $original = $message->getOriginalMessage();
        $envelope = $message->getEnvelope();

        $from = $original instanceof Message
            ? $original->getHeaders()->get('From')?->getAddresses()[0] ?? null
            : null;

        // Symfony has already left Bcc out of what it built and given it a Message-ID.
        $raw = $message->toString();

        $address = ($from ?? $envelope->getSender())->getAddress();
        $recipients = array_values(array_map(fn (Address $recipient) => $recipient->getAddress(), $envelope->getRecipients()));
        $send = fn (): array => $this->deliver($this->mailboxes->idFor($address), $raw, $recipients);

        try {
            $answer = $send();
        } catch (ArcoMailRefused $e) {
            if ($e->status !== 404 || $e->errorCode !== 'not_found') {
                throw $e;
            }

            // The cached mailbox may be gone, or replaced by another with the same address.
            $this->mailboxes->forget();
            $answer = $send();
        }

        $message->setMessageId($answer['id']);

        if ($original instanceof Message) {
            $original->getHeaders()->addTextHeader('X-Arco-Send-Id', $answer['id']);
        }
    }

    /**
     * In the request body when it fits, otherwise uploaded first.
     *
     * @param  list<string>  $recipients
     * @return array{id: string, message_id: string}
     */
    private function deliver(string $mailboxId, string $raw, array $recipients): array
    {
        $key = $this->idempotencyKey($raw);

        if (strlen($raw) <= $this->directMaxBytes) {
            try {
                return $this->client->send($mailboxId, $raw, $recipients, $key);
            } catch (ArcoMailRefused $e) {
                // The server's limit for a request body is lower than ours.
                if ($e->status !== 413 || $e->errorCode !== 'use_upload') {
                    throw $e;
                }
            }
        }

        return $this->client->sendUpload($mailboxId, $this->client->upload($raw), $recipients, $key);
    }

    /**
     * The message's Message-ID. Without one the API accepts (1 to 255 printable ASCII characters),
     * a hash of the message, so that sending the same bytes again is still recognised.
     */
    private function idempotencyKey(string $raw): string
    {
        $headers = preg_split('/\r?\n\r?\n/', $raw, 2)[0];
        $unfolded = preg_replace('/\r?\n(?=[ \t])/', '', $headers);

        preg_match('/^Message-ID:[ \t]*<?([^<>\r\n]*?)>?[ \t\r]*$/mi', $unfolded, $matches);
        $id = $matches[1] ?? '';

        return preg_match('/^[\x21-\x7E]{1,255}$/D', $id) === 1 ? $id : hash('sha256', $raw);
    }
}
