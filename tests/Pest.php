<?php

declare(strict_types=1);

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Liberu\Ecommerce\Recommendations\Api\Http\Scope;
use Liberu\Ecommerce\Recommendations\Api\Tests\Fixtures\ApiActor;
use Liberu\Ecommerce\Recommendations\Api\Tests\Fixtures\FakeCatalogue;
use Liberu\Ecommerce\Recommendations\Api\Tests\Fixtures\FakeShopper;
use Liberu\Ecommerce\Recommendations\Api\Tests\Fixtures\FakeSignalSource;
use Liberu\Ecommerce\Recommendations\Api\Tests\TestCase;
use Liberu\Ecommerce\Recommendations\Data\CatalogueItem;
use Liberu\Ecommerce\Recommendations\Data\Interaction;
use Liberu\Ecommerce\Recommendations\Enums\SignalKind;

/*
 * Both suites get the same case: the unit suite asserts on the route table, the
 * failure map and the OpenAPI document, which are properties of a booted
 * application rather than of a class in isolation.
 */
uses(TestCase::class)->in('Feature');
uses(TestCase::class)->in('Unit');

/*
 * No test inherits a binding, and no test inherits a retention window. A suite
 * that leaked either would prove the opposite of what half of it claims about an
 * unbound seam.
 */
uses()->beforeEach(function (): void {
    // Fixed, so a window is a window and not a function of the day the suite ran.
    Carbon::setTestNow('2026-06-15 12:00:00');

    Config::set('recommendations.seams.signal_source', null);
    Config::set('recommendations.seams.catalogue', null);
    Config::set('recommendations.seams.shopper', null);
    Config::set('recommendations.retention.signal_days', null);
    Config::set('recommendations.k_anonymity.minimum_subjects', 5);
})->afterEach(function (): void {
    Carbon::setTestNow();
})->in('Feature');

/**
 * A credential for one merchant, carrying exactly the abilities named.
 *
 * The default is reading, which is a shopper's token, and deliberately not
 * operating and not platform privacy.
 *
 * @param  list<string>  $abilities
 */
function actor(array $abilities = [Scope::READ], ?string $tenant = 'merchant-a'): ApiActor
{
    return ApiActor::query()->create(['team_id' => $tenant, 'abilities' => $abilities]);
}

function operator(string $tenant = 'merchant-a'): ApiActor
{
    return actor([Scope::OPERATE], $tenant);
}

function platform(string $tenant = 'merchant-a'): ApiActor
{
    return actor([Scope::PLATFORM_PRIVACY], $tenant);
}

function subjectOf(ApiActor $actor): string
{
    return (string) $actor->getAuthIdentifier();
}

/** The base path every route on this surface hangs off. */
function api(string $path = ''): string
{
    return rtrim('/api/recommendations/'.ltrim($path, '/'), '/');
}

function at(string $when = '2026-06-01 12:00:00'): string
{
    return Carbon::parse($when)->toIso8601String();
}

/**
 * Record one interaction through the API, the way a storefront would.
 *
 * @return array<string, mixed>
 */
function signal(ApiActor $operator, string $productRef, string $sourceRef, string $subjectRef = '', string $groupRef = '', string $kind = 'purchase', string $when = '2026-06-01 12:00:00'): array
{
    return (array) test()->actingAs($operator)->postJson(api('signals'), array_filter([
        'product_ref' => $productRef,
        'kind' => $kind,
        'source_ref' => $sourceRef,
        'occurred_at' => at($when),
        'subject_ref' => $subjectRef,
        'group_ref' => $groupRef,
    ], static fn (string $value): bool => $value !== ''))->json();
}

/**
 * Two products bought together by `$shoppers` distinct people, which is what
 * gets a collaborative claim past the anonymity floor.
 */
function coPurchases(ApiActor $operator, string $left = 'sku-a', string $right = 'sku-b', int $shoppers = 5): void
{
    foreach (range(1, $shoppers) as $n) {
        signal($operator, $left, "order-{$n}-{$left}", "person-{$n}", "order-{$n}");
        signal($operator, $right, "order-{$n}-{$right}", "person-{$n}", "order-{$n}");
    }
}

/** Run one strategy through the API and hand back the run payload. */
function generate(ApiActor $operator, string $strategy = 'collaborative', int $windowDays = 30): array
{
    return (array) test()->actingAs($operator)
        ->postJson(api('generation-runs'), ['strategy' => $strategy, 'window_days' => $windowDays])
        ->json('data');
}

/** @param  list<Interaction>  $offers */
function bindSignalSource(array $offers = []): FakeSignalSource
{
    $source = new FakeSignalSource($offers);
    Config::set('recommendations.seams.signal_source', $source);

    return $source;
}

function offer(string $productRef, string $sourceRef, string $subjectRef = '', string $groupRef = '', SignalKind $kind = SignalKind::Purchase): Interaction
{
    return new Interaction($productRef, $kind, $sourceRef, Carbon::parse('2026-06-01 12:00:00'), $subjectRef, $groupRef);
}

/** @param  array<string, CatalogueItem>  $items */
function bindCatalogue(array $items = []): FakeCatalogue
{
    $catalogue = new FakeCatalogue($items);
    Config::set('recommendations.seams.catalogue', $catalogue);

    return $catalogue;
}

/** @param  list<string>  $cart */
function bindShopper(array $cart = []): FakeShopper
{
    $shopper = new FakeShopper($cart);
    Config::set('recommendations.seams.shopper', $shopper);

    return $shopper;
}

/** @return array<string, mixed> */
function serve(ApiActor $operator, array $body = []): array
{
    return (array) test()->actingAs($operator)
        ->postJson(api('placements'), array_merge(['slot' => 'product-page'], $body))
        ->json('data');
}
