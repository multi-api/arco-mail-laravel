<?php

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Mail;

it('registers the arcomail mailer', function () {
    expect(config('mail.mailers.arcomail.transport'))->toBe('arcomail')
        ->and(config('mail.mailers.arcomail.timeout'))->toBe(5);
});

it('refuses to build without a key', function () {
    config(['arco-mail.key' => null]);

    Mail::mailer('arcomail');
})->throws(InvalidArgumentException::class, 'ARCO_MAIL_KEY');

it('publishes the config', function () {
    $path = config_path('arco-mail.php');
    File::delete($path);

    try {
        $this->artisan('vendor:publish', ['--tag' => 'arco-mail-config'])->assertSuccessful();

        expect(require $path)->toMatchArray([
            'url' => 'https://arcomail.app',
            'timeout' => 60,
            'direct_max_bytes' => 4_000_000,
            'mailbox_cache_seconds' => 600,
        ]);
    } finally {
        File::delete($path);
    }
});
