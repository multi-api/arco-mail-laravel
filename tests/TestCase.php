<?php

namespace Multiapi\ArcoMail\Tests;

use Multiapi\ArcoMail\ArcoMailServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
    protected function getPackageProviders($app): array
    {
        return [ArcoMailServiceProvider::class];
    }

    protected function resolveApplicationConfiguration($app): void
    {
        parent::resolveApplicationConfiguration($app);

        // Stands in for the application's config/mail.php, which loads before the package registers.
        $app['config']->set('mail.mailers.arcomail', ['timeout' => 5]);
    }
}
