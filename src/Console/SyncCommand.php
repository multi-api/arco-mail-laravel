<?php

namespace Multiapi\ArcoMail\Console;

use Illuminate\Console\Command;
use Multiapi\ArcoMail\Receiving\Inbox;
use Symfony\Component\Mailer\Exception\TransportException;

class SyncCommand extends Command
{
    protected $signature = 'arco-mail:sync
        {--mailbox=* : A mailbox id to read instead of the configured ones}
        {--skip-existing : Move the cursor to the end of the feed without firing events}';

    protected $description = 'Read the Arco Mail message feed and fire ArcoMailReceived for each new message';

    public function handle(Inbox $inbox): int
    {
        $mailboxes = $this->option('mailbox') ?: $inbox->mailboxIds();
        $failed = false;

        foreach ($mailboxes as $mailboxId) {
            try {
                $fired = $inbox->sync($mailboxId, (bool) $this->option('skip-existing'));
            } catch (TransportException $e) {
                // ArcoMailRefused included: a 429 or 503 is tried again on the next run, from the same cursor.
                $this->components->error("{$mailboxId}: {$e->getMessage()}");
                $failed = true;

                continue;
            }

            match ($fired) {
                null => $this->components->warn("{$mailboxId}: another sync of this mailbox is running."),
                default => $this->components->info("{$mailboxId}: {$fired} new."),
            };
        }

        $inbox->prune();

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
