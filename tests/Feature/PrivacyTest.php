<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Config;

it('exports one person\'s signals and placements, with the merchant on every row', function () {
    $operator = operator();
    signal($operator, 'sku-a', 'order-1', 'person-1', 'order-1');
    serve($operator, ['subject_ref' => 'person-1']);

    $this->actingAs(platform())->postJson(api('subject-records'), ['subject_ref' => 'person-1'])
        ->assertOk()
        ->assertJsonPath('data.subject_ref', 'person-1')
        ->assertJsonPath('data.signals.0.tenant_id', 'merchant-a')
        ->assertJsonPath('data.signals.0.product_ref', 'sku-a')
        ->assertJsonPath('data.placements.0.tenant_id', 'merchant-a')
        ->assertJsonCount(1, 'data.signals')
        ->assertJsonCount(1, 'data.placements');
});

/*
 * Person-wide across every merchant, because the domain's export is. A
 * subject-access request is about a person and not about a merchant, and the
 * credential's own tenant is not consulted.
 */
it('walks every merchant rather than the credential\'s own', function () {
    signal(operator(), 'sku-a', 'order-1', 'person-1', 'order-1');
    signal(operator('merchant-b'), 'sku-b', 'order-2', 'person-1', 'order-2');

    $this->actingAs(platform('merchant-a'))->postJson(api('subject-records'), ['subject_ref' => 'person-1'])
        ->assertOk()
        ->assertJsonCount(2, 'data.signals');
});

it('answers a person it holds nothing about with empty lists rather than a 404', function () {
    $this->actingAs(platform())->postJson(api('subject-records'), ['subject_ref' => 'a-stranger'])
        ->assertOk()
        ->assertJsonPath('data.signals', [])
        ->assertJsonPath('data.placements', []);
});

/*
 * The asymmetry, on the face of the answer. The person goes and the arithmetic
 * stays, because an affinity is a claim about a pair of products held anonymous
 * by the generation floor — and a caller who cannot see the retained count
 * cannot audit that claim.
 */
it('erases the person and says how much arithmetic it kept', function () {
    $operator = operator();
    coPurchases($operator);
    generate($operator);
    serve($operator, ['anchor_ref' => 'sku-a', 'subject_ref' => 'person-1']);

    $this->actingAs(platform())->postJson(api('erasures'), ['subject_ref' => 'person-1'])
        ->assertOk()
        ->assertJsonPath('data.subject_ref', 'person-1')
        ->assertJsonPath('data.signals_deleted', 2)
        ->assertJsonPath('data.placements_deleted', 1)
        ->assertJsonPath('data.affinities_retained', 2);

    $this->actingAs(platform())->postJson(api('subject-records'), ['subject_ref' => 'person-1'])
        ->assertJsonPath('data.signals', [])
        ->assertJsonPath('data.placements', []);
});

it('refuses to prune when this deployment has configured no retention window', function () {
    $operator = operator();
    signal($operator, 'sku-a', 'order-1', 'person-1', 'order-1');

    $this->actingAs(platform())->postJson(api('signal-prunings'))
        ->assertStatus(503)
        ->assertJsonPath('error.code', 'retention_window_unknown')
        ->assertJsonPath('error.resubmittable', true);
});

/*
 * Unknown is not zero. A signal written before a window existed carries no
 * expiry and pruning will never reach it, which is a standing fact the report
 * carries rather than a silent gap in what retention covers.
 */
it('prunes what has expired and counts what it can never reach', function () {
    $operator = operator();
    signal($operator, 'sku-old', 'order-old', 'person-1', 'order-old');

    Config::set('recommendations.retention.signal_days', 7);

    signal($operator, 'sku-new', 'order-new', 'person-1', 'order-new', when: '2026-06-01 12:00:00');
    signal($operator, 'sku-anon', 'order-anon');

    $this->actingAs(platform())->postJson(api('signal-prunings'))
        ->assertOk()
        ->assertJsonPath('data.deleted', 1)
        ->assertJsonPath('data.unbounded', 1);
});

it('keeps all three privacy operations off a merchant\'s credential', function () {
    $operator = operator();

    foreach (['subject-records', 'erasures', 'signal-prunings'] as $path) {
        $this->actingAs($operator)->postJson(api($path), ['subject_ref' => 'person-1'])
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'insufficient_scope');
    }
});

it('requires a subject on both person-wide operations', function () {
    foreach (['subject-records', 'erasures'] as $path) {
        $this->actingAs(platform())->postJson(api($path), [])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'validation_failed');
    }
});
