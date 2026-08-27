<?php

declare(strict_types=1);

use Liberu\Ecommerce\Recommendations\Api\Tests\Fixtures\ApiActor;
use Liberu\Ecommerce\Recommendations\Data\CatalogueItem;

/**
 * Curate one claim so a slot has something to draw on.
 *
 * @return array<string, mixed>
 */
function claim(ApiActor $operator, string $from, string $to, float $score = 1.0): array
{
    return (array) test()->actingAs($operator)
        ->postJson(api('affinities'), ['from_ref' => $from, 'to_ref' => $to, 'score' => $score])
        ->json('data');
}

/*
 * The five states the application this module replaces published as one empty
 * list. Each is a different thing for an operator to do about it, and telling
 * them apart is the whole reason this surface returns what it returns.
 */
it('names the precondition when nothing is bound and nothing is recorded', function () {
    expect(serve(operator()))
        ->toMatchArray(['returned' => 0, 'refusal' => 'no_signal_source_bound'])
        ->and(serve(operator())['entries'])->toBe([]);
});

it('says a source is bound and nothing has been recorded', function () {
    bindSignalSource();

    expect(serve(operator())['refusal'])->toBe('no_signals_recorded');
});

it('says signals exist and the generator has never run', function () {
    $operator = operator();
    signal($operator, 'sku-a', 'order-1-a', 'person-1', 'order-1');

    expect(serve($operator)['refusal'])->toBe('no_generation_run');
});

it('says the generator has run and no claim names this anchor', function () {
    $operator = operator();
    coPurchases($operator);
    generate($operator);

    expect(serve($operator, ['anchor_ref' => 'sku-nobody-claims'])['refusal'])
        ->toBe('no_affinities_for_anchor');
});

/*
 * Every candidate removed, and the payload says by what. "You asked for ten and
 * got none" is answerable from the response alone rather than from a log.
 */
it('says every candidate was excluded, and by what', function () {
    $operator = operator();
    claim($operator, 'sku-a', 'sku-b');
    claim($operator, 'sku-a', 'sku-c');
    bindCatalogue(['sku-b' => new CatalogueItem('sku-b', suppressed: true)]);

    $placement = serve($operator, ['anchor_ref' => 'sku-a']);

    expect($placement)
        ->toMatchArray(['returned' => 0, 'refusal' => 'all_candidates_excluded'])
        ->and($placement['explanation']['exclusions'])->toBe(['suppressed' => 1, 'unresolvable_ref' => 1])
        ->and($placement['explanation']['candidates_examined'])->toBe(2);
});

/*
 * A reference the catalogue cannot resolve is reported rather than dropped. The
 * application this module replaces filtered it out after hydration, so asking
 * for ten and getting four had no explanation anywhere.
 */
it('publishes an unresolvable reference by name rather than shortening the list', function () {
    $operator = operator();
    claim($operator, 'sku-a', 'sku-gone');
    claim($operator, 'sku-a', 'sku-b');
    bindCatalogue(['sku-b' => new CatalogueItem('sku-b')]);

    $placement = serve($operator, ['anchor_ref' => 'sku-a']);

    expect($placement['returned'])->toBe(1)
        ->and($placement['excluded'])->toHaveCount(1)
        ->and($placement['excluded'][0])
        ->toMatchArray(['product_ref' => 'sku-gone', 'excluded_for' => 'unresolvable_ref']);
});

/*
 * An unbound seam removes exactly the claim it controls and records that it went
 * unchecked. Neither flag is decoration: `catalogue_checked: false` is the
 * difference between "in stock" and "nobody asked".
 */
it('records which exclusions were never evaluated at all', function () {
    $operator = operator();
    claim($operator, 'sku-a', 'sku-b');

    expect(serve($operator, ['anchor_ref' => 'sku-a'])['explanation'])
        ->toMatchArray(['catalogue_checked' => false, 'cart_checked' => false]);

    bindCatalogue(['sku-b' => new CatalogueItem('sku-b')]);
    bindShopper(['sku-c']);

    expect(serve($operator, ['anchor_ref' => 'sku-a', 'subject_ref' => 'person-1'])['explanation'])
        ->toMatchArray(['catalogue_checked' => true, 'cart_checked' => true]);
});

it('counts an already-purchased and an already-in-cart removal separately', function () {
    $operator = operator();
    claim($operator, 'sku-a', 'sku-b');
    claim($operator, 'sku-a', 'sku-c');
    claim($operator, 'sku-a', 'sku-d');
    signal($operator, 'sku-b', 'order-9', 'person-1', 'order-9');
    bindShopper(['sku-c']);

    $placement = serve($operator, ['anchor_ref' => 'sku-a', 'subject_ref' => 'person-1']);

    expect($placement['explanation']['exclusions'])
        ->toBe(['already_purchased' => 1, 'already_in_cart' => 1])
        ->and($placement['returned'])->toBe(1);
});

/*
 * A curated claim outranks a computed one of any score. The entry says which
 * produced it, so a merchandiser can see their hand in the list.
 */
it('ranks a curated claim above a computed one and names which produced each', function () {
    $operator = operator();
    coPurchases($operator, 'sku-a', 'sku-b');
    generate($operator);
    claim($operator, 'sku-a', 'sku-z', 0.01);

    $placement = serve($operator, ['anchor_ref' => 'sku-a']);

    expect($placement['entries'][0])->toMatchArray(['product_ref' => 'sku-z', 'strategy' => 'manual', 'position' => 1])
        ->and($placement['entries'][1])->toMatchArray(['product_ref' => 'sku-b', 'strategy' => 'collaborative', 'position' => 2])
        ->and($placement['explanation']['by_strategy'])->toBe(['manual' => 1, 'collaborative' => 1]);
});

/*
 * Persist before transmitting. The id on the answer addresses the row, so the
 * explanation a shopper saw and the one an operator reads back are one thing
 * rather than two that can disagree.
 */
it('records the placement before it returns it, and reads back the same answer', function () {
    $operator = operator();
    claim($operator, 'sku-a', 'sku-b');

    $served = serve($operator, ['anchor_ref' => 'sku-a', 'subject_ref' => 'person-1']);

    expect($served['id'])->toBeInt();

    $this->actingAs($operator)->getJson(api("placements/{$served['id']}"))
        ->assertOk()
        ->assertExactJson(['data' => $served]);
});

/*
 * A score without its evidence is unfalsifiable, which is what the application
 * this module replaces shipped: a frequency divided by an assumed maximum of a
 * hundred, so a pair bought together 100 times and one bought together 5,000
 * times both scored 1.0.
 */
it('carries the score and the evidence that produced every entry', function () {
    $operator = operator();
    coPurchases($operator);
    generate($operator);

    $entry = serve($operator, ['anchor_ref' => 'sku-a'])['entries'][0];

    expect($entry['evidence_count'])->toBe(5)
        ->and($entry['raw_score'])->toEqual(1.0)
        ->and($entry['normalised_score'])->toEqual(1.0);
});

it('stores the seed it was given, so variety is reproducible', function () {
    $operator = operator();
    claim($operator, 'sku-a', 'sku-b');
    claim($operator, 'sku-a', 'sku-c');

    $first = serve($operator, ['anchor_ref' => 'sku-a', 'seed' => 77]);
    $second = serve($operator, ['anchor_ref' => 'sku-a', 'seed' => 77]);

    expect($first['seed'])->toBe(77)
        ->and(array_column($second['entries'], 'product_ref'))
        ->toBe(array_column($first['entries'], 'product_ref'));
});

it('answers the same request the same way twice with no seed at all', function () {
    $operator = operator();
    claim($operator, 'sku-a', 'sku-b');
    claim($operator, 'sku-a', 'sku-c');

    $first = serve($operator, ['anchor_ref' => 'sku-a']);
    $second = serve($operator, ['anchor_ref' => 'sku-a']);

    expect($first['seed'])->toBeNull()
        ->and(array_column($second['entries'], 'product_ref'))
        ->toBe(array_column($first['entries'], 'product_ref'));
});

/*
 * Refused rather than clamped. A surface that asked for a thousand and silently
 * got a hundred cannot tell that from a catalogue with a hundred candidates in
 * it, which is the same confusion between silence and absence this whole package
 * is shaped around.
 */
it('refuses a limit it will not serve rather than quietly serving fewer', function () {
    $this->actingAs(operator())->postJson(api('placements'), ['slot' => 'product-page', 'limit' => 1000])
        ->assertStatus(422)
        ->assertJsonPath('error.code', 'validation_failed');
});

it('fills an unanchored slot from popularity without falling back to it from an anchored one', function () {
    $operator = operator();
    coPurchases($operator);
    generate($operator, 'popularity');

    expect(serve($operator, ['limit' => 2]))
        ->toMatchArray(['anchor_ref' => '', 'refusal' => null, 'returned' => 2]);

    expect(serve($operator, ['anchor_ref' => 'sku-a'])['refusal'])
        ->toBe('no_affinities_for_anchor');
});
