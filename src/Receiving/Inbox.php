<?php

namespace Multiapi\ArcoMail\Receiving;

use Illuminate\Contracts\Cache\Repository;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\ConnectionInterface;
use Multiapi\ArcoMail\ArcoMailClient;
use Multiapi\ArcoMail\Events\ArcoMailReceived;
use RuntimeException;
use Throwable;

/**
 * Reads the message feed of the mailboxes and fires ArcoMailReceived once for each new message.
 *
 * The feed's cursor is kept per mailbox in arco_mail_cursors, and every message that fired its event in
 * arco_mail_messages. That record, not the cursor, is what makes the event fire once: a page read again,
 * after a failure or a lost cursor, fires nothing for the messages it already fired.
 */
class Inbox
{
    /**
     * @param  array{mailboxes: list<string>, skip_folders: list<string>, page_size: int, remember_days: int}  $config
     */
    public function __construct(
        private readonly ArcoMailClient $client,
        private readonly ConnectionInterface $db,
        private readonly Repository $cache,
        private readonly Dispatcher $events,
        private readonly array $config,
    ) {}

    /**
     * The ids of the mailboxes to read: those configured, by id or address, or else every one the key can read.
     *
     * @return list<string>
     */
    public function mailboxIds(): array
    {
        $configured = $this->config['mailboxes'];

        if ($configured !== [] && ! array_filter($configured, fn (string $entry) => str_contains($entry, '@'))) {
            return $configured;
        }

        $readable = array_filter($this->client->mailboxes(), fn (array $mailbox) => ($mailbox['can_read'] ?? false) === true);

        if ($configured === []) {
            return array_values(array_column($readable, 'id'));
        }

        $byAddress = array_column(array_map(fn (array $mailbox) => [mb_strtolower($mailbox['address']), $mailbox['id']], $readable), 1, 0);

        return array_map(function (string $entry) use ($byAddress): string {
            if (! str_contains($entry, '@')) {
                return $entry;
            }

            return $byAddress[mb_strtolower($entry)]
                ?? throw new RuntimeException("The Arco Mail API key cannot read the mailbox {$entry}.");
        }, $configured);
    }

    public function wants(string $mailboxId): bool
    {
        return in_array($mailboxId, $this->mailboxIds(), true);
    }

    /**
     * Reads the mailbox's feed from its cursor to the end.
     *
     * @param  bool  $skip  move the cursor to the end without firing anything
     * @return int|null how many events were fired; null when another sync of the mailbox is running
     */
    public function sync(string $mailboxId, bool $skip = false): ?int
    {
        $lock = $this->cache->lock('arco-mail:sync:'.$mailboxId, 600);

        if (! $lock->get()) {
            return null;
        }

        try {
            return $this->read($mailboxId, $skip);
        } finally {
            $lock->release();
        }
    }

    /** Forgets the messages that fired their event more than remember_days ago. */
    public function prune(): int
    {
        return $this->db->table('arco_mail_messages')
            ->where('created_at', '<', now()->subDays($this->config['remember_days']))
            ->delete();
    }

    private function read(string $mailboxId, bool $skip): int
    {
        $cursor = $this->db->table('arco_mail_cursors')->where('mailbox_id', $mailboxId)->value('cursor');
        $fired = 0;

        do {
            $page = $this->client->messages($mailboxId, $cursor, $this->config['page_size']);

            foreach ($skip ? [] : $page['items'] as $item) {
                if (! in_array($item['folder'] ?? null, $this->config['skip_folders'], true) && $this->fire($mailboxId, $item)) {
                    $fired++;
                }
            }

            // Null only when no cursor was sent and nothing matched; the same cursor when nothing is new.
            $previous = $cursor;
            $cursor = $page['next_cursor'] ?? $cursor;

            if ($cursor !== $previous) {
                $this->db->table('arco_mail_cursors')->upsert(
                    ['mailbox_id' => $mailboxId, 'cursor' => $cursor, 'updated_at' => now()],
                    ['mailbox_id'],
                );
            }
        } while ($page['has_more'] && $cursor !== $previous);

        return $fired;
    }

    /** @param  array<string, mixed>  $item */
    private function fire(string $mailboxId, array $item): bool
    {
        $claimed = $this->db->table('arco_mail_messages')->insertOrIgnore([
            'mailbox_id' => $mailboxId,
            'message_id' => $item['id'],
            'created_at' => now(),
        ]) === 1;

        if (! $claimed) {
            return false;
        }

        try {
            $this->events->dispatch(new ArcoMailReceived($mailboxId, $item));
        } catch (Throwable $e) {
            // Not fired: the next sync reads this page again and fires it then.
            $this->db->table('arco_mail_messages')
                ->where('mailbox_id', $mailboxId)
                ->where('message_id', $item['id'])
                ->delete();

            throw $e;
        }

        return true;
    }
}
