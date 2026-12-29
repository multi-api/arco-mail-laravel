<?php

namespace Multiapi\ArcoMail\Receiving;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Multiapi\ArcoMail\ArcoMailRefused;

/**
 * Reads one mailbox's feed, started by a message.received webhook once the message can be in the feed.
 *
 * The webhooks of one mailbox within the same 30 seconds share one job.
 */
class SyncMailbox implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public const WINDOW = 30;

    public int $tries = 5;

    public int $uniqueFor = 600;

    public function __construct(
        public readonly string $mailboxId,
        public readonly int $window,
    ) {}

    /** Starts the sync of the window the current time falls in, once its last message can be listed. */
    public static function after(string $mailboxId, int $feedLag): void
    {
        $now = now()->getTimestamp();
        $window = intdiv($now, self::WINDOW);

        static::dispatch($mailboxId, $window)
            ->onConnection(config('arco-mail.receive.queue_connection'))
            ->onQueue(config('arco-mail.receive.queue'))
            ->delay(($window + 1) * self::WINDOW + $feedLag - $now);
    }

    public function uniqueId(): string
    {
        return $this->mailboxId.'|'.$this->window;
    }

    public function handle(Inbox $inbox): void
    {
        if (! $inbox->wants($this->mailboxId)) {
            return;
        }

        try {
            $fired = $inbox->sync($this->mailboxId);
        } catch (ArcoMailRefused $e) {
            if ($e->status !== 429 && $e->status !== 503) {
                throw $e;
            }

            $this->release($e->retryAfter ?? 60);

            return;
        }

        // Another sync of the mailbox is running and may have started before the message was listed.
        if ($fired === null) {
            $this->release(self::WINDOW);
        }
    }
}
