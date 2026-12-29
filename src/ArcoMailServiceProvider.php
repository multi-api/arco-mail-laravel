<?php

namespace Multiapi\ArcoMail;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;
use Multiapi\ArcoMail\Console\SyncCommand;
use Multiapi\ArcoMail\Receiving\Inbox;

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

        $this->app->bind(ArcoMailClient::class, fn ($app) => new ArcoMailClient(
            $app->make(Factory::class),
            config('arco-mail.url'),
            $this->key(),
            (int) config('arco-mail.timeout'),
        ));

        $this->app->bind(Inbox::class, fn ($app) => new Inbox(
            $app->make(ArcoMailClient::class),
            $app->make('db')->connection(config('arco-mail.receive.connection')),
            $app->make('cache')->store(),
            $app->make(Dispatcher::class),
            config('arco-mail.receive'),
        ));
    }

    public function boot(): void
    {
        $this->publishes([
            __DIR__.'/../config/arco-mail.php' => config_path('arco-mail.php'),
        ], 'arco-mail-config');

        $this->publishesMigrations([
            __DIR__.'/../database/migrations' => database_path('migrations'),
        ], 'arco-mail-migrations');

        if ($this->app->runningInConsole()) {
            $this->commands([SyncCommand::class]);
        }

        $this->loadRoutesFrom(__DIR__.'/../routes/webhook.php');

        Mail::extend('arcomail', function (array $config = []): ArcoMailTransport {
            $client = new ArcoMailClient(
                $this->app->make(Factory::class),
                config('arco-mail.url'),
                $this->key(),
                (int) ($config['timeout'] ?? config('arco-mail.timeout')),
            );

            return new ArcoMailTransport($client, new MailboxDirectory(
                $client,
                $this->app->make('cache')->store(),
                (int) config('arco-mail.mailbox_cache_seconds'),
            ), (int) config('arco-mail.direct_max_bytes'));
        });
    }

    private function key(): string
    {
        $key = config('arco-mail.key');

        if (blank($key)) {
            throw new InvalidArgumentException('Arco Mail needs an API key: set ARCO_MAIL_KEY.');
        }

        return $key;
    }
}
