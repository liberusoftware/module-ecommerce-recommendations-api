<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Config;

it('records a claim curated by hand', function () {
    $this->actingAs(operator())->postJson(api('affinities'), [
        'from_ref' => 'sku-a',
        'to_ref' => 'sku-b',
        'score' => 0.9,
    ])
        ->assertStatus(201)
        ->assertJsonPath('data.recording', 'recorded');
});

it('refreshes a claim already curated rather than writing a second one', function () {
    $operator = operator();
    $body = ['from_ref' => 'sku-a', 'to_ref' => 'sku-b'];

    $first = $this->actingAs($operator)->postJson(api('affinities'), $body)->json('data.id');

    $this->actingAs($operator)->postJson(api('affinities'), $body + ['score' => 0.5])
        ->assertOk()
        ->assertJsonPath('data.recording', 'already_recorded')
        ->assertJsonPath('data.id', $first);
});

/*
 * The range is the domain's rule, not this surface's arithmetic. A score above
 * one arrives back under the domain's own name, and nothing is written.
 */
it('lets the domain refuse a score that is not a ratio', function () {
    $this->actingAs(operator())->postJson(api('affinities'), ['from_ref' => 'sku-a', 'to_ref' => 'sku-b', 'score' => 42])
        ->assertStatus(422)
        ->assertJsonPath('error.code', 'score_out_of_range')
        ->assertJsonPath('error.resubmittable', true);
});

it('refuses a claim that names no anchor and one that recommends itself', function () {
    $operator = operator();

    $this->actingAs($operator)->postJson(api('affinities'), ['from_ref' => '', 'to_ref' => 'sku-b'])
        ->assertStatus(422)
        ->assertJsonPath('error.code', 'anchor_required');

    $this->actingAs($operator)->postJson(api('affinities'), ['from_ref' => 'sku-a', 'to_ref' => 'sku-a'])
        ->assertStatus(422)
        ->assertJsonPath('error.code', 'anchor_recommends_itself');
});

it('runs a strategy and reports what it asserted', function () {
    $operator = operator();
    coPurchases($operator);

    $run = generate($operator);

    expect($run)
        ->toMatchArray(['strategy' => 'collaborative', 'state' => 'succeeded', 'failure' => null, 'withheld_below_floor' => 0])
        ->and($run['asserted'])->toBeGreaterThan(0)
        ->and($run['candidates_in'])->toBe($run['asserted']);
});

/*
 * The anonymity floor, visible working. Two shoppers is below the default of
 * five, so the claim is withheld rather than asserted — and the run says so,
 * which is what stops an operator inferring a broken generator from an empty
 * table.
 */
it('reports what the anonymity floor withheld rather than leaving an empty table to explain itself', function () {
    $operator = operator();
    coPurchases($operator, shoppers: 2);

    $run = generate($operator);

    expect($run['state'])->toBe('succeeded')
        ->and($run['asserted'])->toBe(0)
        ->and($run['withheld_below_floor'])->toBeGreaterThan(0)
        ->and($run['k_anonymity_floor'])->toBe(5)
        ->and($run['candidates_in'])->toBe($run['withheld_below_floor']);
});

it('publishes the floor an operator lowered', function () {
    Config::set('recommendations.k_anonymity.minimum_subjects', 2);

    $operator = operator();
    coPurchases($operator, shoppers: 2);

    $run = generate($operator);

    expect($run)
        ->toMatchArray(['k_anonymity_floor' => 2, 'withheld_below_floor' => 0])
        ->and($run['asserted'])->toBeGreaterThan(0);
});

/*
 * 200 and not a 4xx, because the run row was written before the refusal. An
 * operator gets an id they can audit; a 4xx would have thrown it away.
 */
it('answers a failed run with the run rather than with a status', function () {
    $run = generate(operator(), 'manual');

    expect($run['state'])->toBe('failed')
        ->and($run['failure'])->toBe('manual_is_not_generated')
        ->and($run['id'])->toBeInt();
});

it('fails a content-similarity run by name when no catalogue is bound', function () {
    expect(generate(operator(), 'content_similarity'))
        ->toMatchArray(['state' => 'failed', 'failure' => 'no_catalogue_reader_bound']);
});

/*
 * Retraction is the run's job. A claim the newest successful run did not
 * reassert is superseded rather than left standing at whatever score it last
 * held — which is the host defect the domain was extracted to remove.
 */
it('supersedes a claim the newest run did not reassert', function () {
    $operator = operator();
    coPurchases($operator);

    $first = generate($operator);

    expect($first['asserted'])->toBeGreaterThan(0);

    // Nothing happened in the last day, so the second run reasserts nothing and
    // every claim the first one made is superseded rather than left standing.
    $second = generate($operator, windowDays: 1);

    expect($second)
        ->toMatchArray(['candidates_in' => 0, 'asserted' => 0])
        ->and($second['superseded'])->toBe($first['asserted']);
});

it('refuses a strategy the domain does not publish and a window of nothing', function () {
    $operator = operator();

    $this->actingAs($operator)->postJson(api('generation-runs'), ['strategy' => 'astrology'])
        ->assertStatus(422)
        ->assertJsonPath('error.code', 'validation_failed');

    $this->actingAs($operator)->postJson(api('generation-runs'), ['strategy' => 'popularity', 'window_days' => 0])
        ->assertStatus(422)
        ->assertJsonPath('error.code', 'validation_failed');
});
