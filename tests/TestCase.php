<?php

declare(strict_types=1);

namespace Liberu\Ecommerce\Recommendations\Api\Tests;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Liberu\Ecommerce\Recommendations\Api\RecommendationsApiServiceProvider;
use Liberu\Ecommerce\Recommendations\RecommendationsServiceProvider;
use Liberu\PackageTestbench\PackageTestCase;

/**
 * The domain package is named here rather than duplicated into `require-dev`,
 * which would put one package in both sections and warn on `composer validate`.
 *
 * No seam is bound. The default state of the suite is the honest one: nothing
 * feeds this module interactions, nothing resolves a product reference and
 * nothing knows what is in a cart until a test says so.
 */
abstract class TestCase extends PackageTestCase
{
    use RefreshDatabase;

    /** @return array<int, class-string> */
    protected function getPackageProviders($app): array
    {
        return array_values(array_unique(array_merge(
            [RecommendationsServiceProvider::class, RecommendationsApiServiceProvider::class],
            parent::getPackageProviders($app),
        )));
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('database.default', 'testing');
        $app['config']->set('auth.providers.users.model', Fixtures\ApiActor::class);
    }

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/Fixtures/migrations');
    }
}
