<?php

namespace Multiapi\ArcoMail;

use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;

class ArcoMailServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/arco-mail.php', 'arco-mail');

        // The application only has to set MAIL_MAILER=arcomail; its own values win.
        config(['mail.mailers.arcomail' => array_merge(
            ['transport' => 'arcomail'],
            config('mail.mailers.arcomail', []),
        )]);
    }

    public function boot(): void
    {
        $this->publishes([
            __DIR__.'/../config/arco-mail.php' => config_path('arco-mail.php'),
        ], 'arco-mail-config');

        Mail::extend('arcomail', function (array $config = []): ArcoMailTransport {
            if (blank(config('arco-mail.key'))) {
                throw new InvalidArgumentException('The arcomail mailer needs an API key: set ARCO_MAIL_KEY.');
            }

            $client = new ArcoMailClient(
                $this->app->make(Factory::class),
                config('arco-mail.url'),
                config('arco-mail.key'),
                (int) ($config['timeout'] ?? config('arco-mail.timeout')),
            );

            return new ArcoMailTransport($client, new MailboxDirectory(
                $client,
                $this->app->make('cache')->store(),
                (int) config('arco-mail.mailbox_cache_seconds'),
            ), (int) config('arco-mail.direct_max_bytes'));
        });
    }
}
