<?php

namespace Multiapi\ArcoMail;

use Illuminate\Contracts\Cache\Repository;
use Symfony\Component\Mailer\Exception\TransportException;

/** Which of the key's mailboxes a sender address belongs to. */
class MailboxDirectory
{
    public function __construct(
        private readonly ArcoMailClient $client,
        private readonly Repository $cache,
        private readonly int $ttl,
    ) {}

    public function idFor(string $address): string
    {
        $cacheKey = $this->cacheKey();
        $cached = $this->cache->get($cacheKey);
        $mailbox = $this->find($cached ?? [], $address);

        // Also when it may not send: the permission may have been granted since the list was cached.
        if ($mailbox === null || ! $mailbox['can_send']) {
            $mailboxes = $this->client->mailboxes();
            $this->cache->put($cacheKey, $mailboxes, $this->ttl);
            $mailbox = $this->find($mailboxes, $address);
        }

        if ($mailbox === null || ! $mailbox['can_send']) {
            throw new TransportException("The Arco Mail API key cannot send from {$address}.");
        }

        return $mailbox['id'];
    }

    public function forget(): void
    {
        $this->cache->forget($this->cacheKey());
    }

    private function cacheKey(): string
    {
        return 'arco-mail:mailboxes:'.$this->client->keyHash();
    }

    /**
     * @param  list<array{id: string, address: string, can_send: bool}>  $mailboxes
     * @return array{id: string, address: string, can_send: bool}|null
     */
    private function find(array $mailboxes, string $address): ?array
    {
        foreach ($mailboxes as $mailbox) {
            if (mb_strtolower($mailbox['address']) === mb_strtolower($address)) {
                return $mailbox;
            }
        }

        return null;
    }
}
