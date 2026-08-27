<?php

declare(strict_types=1);

namespace Liberu\Ecommerce\Recommendations\Api;

use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * Registers this package's HTTP surface, and nothing else.
 *
 * It binds no interface. The domain's actions and queries are final concrete
 * classes with no constructor arguments, so the container autowires them from a
 * controller signature — and the domain's three seams (`SignalSource`,
 * `CatalogueReader`, `ShopperContext`) are deliberately left unbound. A default
 * bound here would be the host defect this module exists to remove: a signal
 * source answering nothing looks exactly like a shopper with no history.
 *
 * `Config::string()` and `Config::array()` rather than a cast: a host that
 * misconfigures the mount finds out at boot, where a cast would have mounted the
 * surface at a path spelled `Array`.
 *
 * Composer boots nothing: `extra.laravel.providers` is absent and the host's
 * module manager registers this only when the package is named in
 * `MODULES_ENABLED`.
 */
final class RecommendationsApiServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/recommendations-api.php', 'recommendations-api');
    }

    public function boot(): void
    {
        $this->publishes([
            __DIR__.'/../config/recommendations-api.php' => $this->app->configPath('recommendations-api.php'),
        ], 'recommendations-api-config');

        Route::group([
            'prefix' => Config::string('recommendations-api.route.prefix'),
            'middleware' => Config::array('recommendations-api.route.middleware'),
            'domain' => Config::get('recommendations-api.route.domain'),
            'as' => 'recommendations-api.',
        ], fn () => $this->loadRoutesFrom(__DIR__.'/../routes/api.php'));
    }
}
