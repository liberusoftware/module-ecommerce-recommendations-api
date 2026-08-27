<?php

declare(strict_types=1);

use Illuminate\Support\Carbon;

it('records an interaction and answers with the row it wrote', function () {
    $this->actingAs(operator())->postJson(api('signals'), [
        'product_ref' => 'sku-a',
        'kind' => 'view',
        'source_ref' => 'visit-1',
        'occurred_at' => at(),
        'subject_ref' => 'person-1',
    ])
        ->assertStatus(201)
        ->assertJsonPath('data.recording', 'recorded')
        ->assertJsonPath('data.id', 1);
});

/*
 * The natural key is the occurrence, so a retry is safe and answers with the id
 * already written. There is no idempotency key on this surface: a key a client
 * holds is a key a client can change, and the constraint is already in the
 * database.
 */
it('answers a repeat under the natural key without writing a second row', function () {
    $first = signal(operator(), 'sku-a', 'visit-1', 'person-1');
    $second = signal(operator(), 'sku-a', 'visit-1', 'person-1');

    expect($first['data']['recording'])->toBe('recorded')
        ->and($second['data']['recording'])->toBe('already_recorded')
        ->and($second['data']['id'])->toBe($first['data']['id']);
});

/*
 * A signal with no subject is not an error. The module never asks a session who
 * the shopper was, so an interaction nobody can be attached to is a legitimate
 * popularity input rather than something to reject or to invent an identity for.
 */
it('accepts a signal with no subject at all', function () {
    $this->actingAs(operator())->postJson(api('signals'), [
        'product_ref' => 'sku-a',
        'kind' => 'view',
        'source_ref' => 'visit-anon',
        'occurred_at' => at(),
    ])->assertStatus(201);
});

/*
 * The domain owns what an empty reference means, so `present` rather than
 * `required`: an empty one reaches the domain and comes back under the domain's
 * own name instead of as this surface's opinion about references.
 */
it('lets the domain refuse an empty reference under its own name', function () {
    $this->actingAs(operator())->postJson(api('signals'), [
        'product_ref' => '',
        'kind' => 'view',
        'source_ref' => 'visit-1',
        'occurred_at' => at(),
    ])
        ->assertStatus(422)
        ->assertJsonPath('error.code', 'product_reference_required')
        ->assertJsonPath('error.resubmittable', true);
});

it('requires the time a signal happened rather than stamping now on it', function () {
    $this->actingAs(operator())->postJson(api('signals'), [
        'product_ref' => 'sku-a',
        'kind' => 'view',
        'source_ref' => 'visit-1',
    ])
        ->assertStatus(422)
        ->assertJsonPath('error.code', 'validation_failed')
        ->assertJsonStructure(['error' => ['fields' => ['occurred_at']]]);
});

it('refuses to ingest when this deployment has bound no signal source', function () {
    $this->actingAs(operator())->postJson(api('ingestions'), ['since' => at('2026-05-01'), 'until' => at()])
        ->assertStatus(503)
        ->assertJsonPath('error.code', 'no_signal_source_bound')
        ->assertJsonPath('error.resubmittable', true);
});

it('ingests what the bound source offers and reports every outcome', function () {
    $source = bindSignalSource([
        offer('sku-a', 'order-1-a', 'person-1', 'order-1'),
        offer('sku-b', 'order-1-b', 'person-1', 'order-1'),
        offer('sku-a', 'order-1-a', 'person-1', 'order-1'),
        offer('', 'order-1-c', 'person-1', 'order-1'),
    ]);

    $this->actingAs(operator())->postJson(api('ingestions'), ['since' => at('2026-05-01'), 'until' => at()])
        ->assertOk()
        ->assertJsonPath('data.offered', 4)
        ->assertJsonPath('data.recorded', 2)
        ->assertJsonPath('data.already_recorded', 1)
        ->assertJsonPath('data.refused_refs', 1);

    expect($source->sawSince?->toDateString())->toBe('2026-05-01')
        ->and($source->sawUntil)->toBeInstanceOf(Carbon::class);
});

it('refuses a window that ends before it starts', function () {
    bindSignalSource();

    $this->actingAs(operator())->postJson(api('ingestions'), ['since' => at(), 'until' => at('2026-05-01')])
        ->assertStatus(422)
        ->assertJsonPath('error.code', 'validation_failed');
});
