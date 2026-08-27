<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Route;
use Liberu\Ecommerce\Recommendations\Api\Http\Controllers\Controller;
use Liberu\Ecommerce\Recommendations\Api\Http\Scope;
use Liberu\Ecommerce\Recommendations\Contracts\CatalogueReader;
use Liberu\Ecommerce\Recommendations\Contracts\ShopperContext;
use Liberu\Ecommerce\Recommendations\Contracts\SignalSource;

/** @return list<Illuminate\Routing\Route> */
function moduleRoutes(): array
{
    return array_values(array_filter(
        Route::getRoutes()->getRoutes(),
        static fn (Illuminate\Routing\Route $route): bool => str_starts_with($route->uri(), 'api/recommendations'),
    ));
}

/**
 * Every route as `METHOD uri`, with Laravel's synthesised HEAD dropped.
 *
 * @return list<string>
 */
function routeSignatures(): array
{
    return array_map(
        static fn (Illuminate\Routing\Route $route): string => implode('|', array_diff($route->methods(), ['HEAD'])).' '.$route->uri(),
        moduleRoutes(),
    );
}

it('mounts every route under the configured prefix and name', function () {
    expect(moduleRoutes())->toHaveCount(10);

    foreach (moduleRoutes() as $route) {
        expect($route->getName())->toStartWith('recommendations-api.')
            ->and($route->uri())->toStartWith('api/recommendations/');
    }
});

/*
 * Nothing this module stores is edited: a claim is superseded by the next run,
 * a placement records something that happened, a signal leaves by retention or
 * by erasure. The absent DELETE is a gap rather than a principle and
 * `docs/adoption.md` says which.
 */
it('publishes no way to update anything and no way to delete anything', function () {
    foreach (moduleRoutes() as $route) {
        $methods = array_diff($route->methods(), ['HEAD']);

        expect($methods)->not->toContain('PUT')
            ->and($methods)->not->toContain('PATCH')
            ->and($methods)->not->toContain('DELETE');
    }
});

it('defaults the group middleware to an empty array rather than to null', function () {
    expect(Config::get('recommendations-api.route.middleware'))->toBe([])
        ->and(Config::get('recommendations-api.route.domain'))->toBeNull()
        ->and(Config::get('recommendations-api.route.prefix'))->toBe('api/recommendations');
});

/*
 * Nothing is bound as a route model. Type-hinting a domain model in a route
 * signature would couple the transport to the domain's storage, and it would
 * fetch the row before custody was asserted — the one way this surface could
 * answer 403 where it must answer 404.
 */
it('binds no route model and names only a placement in a path', function () {
    foreach (moduleRoutes() as $route) {
        foreach ($route->signatureParameters() as $parameter) {
            $type = $parameter->getType();

            if ($type instanceof ReflectionNamedType && ! $type->isBuiltin()) {
                expect($type->getName())->not->toContain('Recommendations\\Models');
            }
        }

        foreach ($route->parameterNames() as $name) {
            expect($name)->toBeIn(['placement'], $route->uri());
        }
    }
});

it('takes no merchant identifier in any path', function () {
    foreach (moduleRoutes() as $route) {
        expect($route->uri())->not->toContain('tenant')
            ->not->toContain('team')
            ->not->toContain('store')
            ->not->toContain('merchant');
    }
});

it('publishes an ability for every routed action, and only abilities it defines', function () {
    foreach (moduleRoutes() as $route) {
        $controller = $route->getController();

        expect($controller)->toBeInstanceOf(Controller::class);

        $scope = $controller->scopes()[$route->getActionMethod()] ?? null;

        expect($scope)->toBeIn(Scope::all(), $route->uri().' '.$route->getActionMethod());
    }
});

/*
 * The split is by whose records the ability reaches. The sharpest line is the
 * last one: export and erasure walk one person across every tenant and pruning
 * takes no tenant at all, so none of the three is a merchant's.
 */
it('keeps the three abilities apart', function () {
    $byScope = [];

    foreach (moduleRoutes() as $route) {
        $controller = $route->getController();
        $scope = (string) ($controller->scopes()[$route->getActionMethod()] ?? '');
        $byScope[$scope][] = implode('|', array_diff($route->methods(), ['HEAD'])).' '.$route->uri();
    }

    foreach (array_keys($byScope) as $scope) {
        sort($byScope[$scope]);
    }

    expect($byScope[Scope::READ])->toBe([
        'GET api/recommendations/my-placements/{placement}',
    ]);

    expect($byScope[Scope::OPERATE])->toBe([
        'GET api/recommendations/placements/{placement}',
        'POST api/recommendations/affinities',
        'POST api/recommendations/generation-runs',
        'POST api/recommendations/ingestions',
        'POST api/recommendations/placements',
        'POST api/recommendations/signals',
    ]);

    expect($byScope[Scope::PLATFORM_PRIVACY])->toBe([
        'POST api/recommendations/erasures',
        'POST api/recommendations/signal-prunings',
        'POST api/recommendations/subject-records',
    ]);
});

/*
 * The self-only ability is exactly the one whose controller never reads a
 * caller-supplied subject. Asserted over the source rather than the route table,
 * because the property is about what the controller *can* do — and a subject
 * legitimately arrives in a body elsewhere on this surface, which is what makes
 * the split worth asserting rather than assuming.
 */
it('never reads a caller-supplied subject under an ability that acts for the holder', function () {
    $selfOnly = [];

    foreach (moduleRoutes() as $route) {
        $controller = $route->getController();
        $scope = (string) ($controller->scopes()[$route->getActionMethod()] ?? '');

        if (in_array($scope, Scope::selfOnly(), true)) {
            $selfOnly[$controller::class] = true;
        }
    }

    expect(array_keys($selfOnly))->toHaveCount(1);

    foreach (array_keys($selfOnly) as $class) {
        $source = (string) file_get_contents((string) (new ReflectionClass($class))->getFileName());

        expect($source)->not->toContain('namedSubject(');
    }
});

it('adds no throttle and therefore promises no wait', function () {
    $middlewares = [];

    foreach (moduleRoutes() as $route) {
        $middlewares = array_merge($middlewares, array_map(
            static fn (mixed $middleware): string => is_string($middleware) ? $middleware : '',
            $route->gatherMiddleware(),
        ));
    }

    expect($middlewares)->toBe([]);
});

it('publishes its config for a host to override', function () {
    expect(file_exists(dirname(__DIR__, 2).'/config/recommendations-api.php'))->toBeTrue()
        ->and(Config::get('recommendations-api.actor.tenant_attribute'))->toBe('team_id')
        ->and(Config::get('recommendations-api.actor.subject_attribute'))->toBeNull();
});

/*
 * None of the three seams is bound here, and the module is inert rather than
 * wrong for it. Binding a default would be the host defect this module removes:
 * a signal source answering nothing looks exactly like a shopper with no
 * history.
 */
it('binds none of the domain seams', function () {
    expect(Config::get('recommendations.seams.signal_source'))->toBeNull()
        ->and(Config::get('recommendations.seams.catalogue'))->toBeNull()
        ->and(Config::get('recommendations.seams.shopper'))->toBeNull()
        ->and(app()->bound(SignalSource::class))->toBeFalse()
        ->and(app()->bound(CatalogueReader::class))->toBeFalse()
        ->and(app()->bound(ShopperContext::class))->toBeFalse();
});

/*
 * Three absences recorded rather than improvised. `ListAffinities` returns
 * Eloquent models and `WithdrawAffinity` takes one, which an `-api` adapter may
 * not import; `PlanPlacement` would serve without persisting, which is the one
 * thing decision 7 forbids.
 */
it('publishes no affinity listing, no withdrawal and no unpersisted serve, and says so', function () {
    foreach (routeSignatures() as $signature) {
        expect($signature)->not->toBe('GET api/recommendations/affinities');
    }

    expect(file_get_contents(dirname(__DIR__, 2).'/docs/adoption.md'))
        ->toContain('ListAffinities')
        ->toContain('WithdrawAffinity')
        ->toContain('PlanPlacement');

    foreach (glob(dirname(__DIR__, 2).'/src/Http/Controllers/*.php') ?: [] as $file) {
        expect(php_strip_whitespace((string) $file))->not->toContain('PlanPlacement');
    }
});
