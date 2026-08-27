<?php

declare(strict_types=1);

use Liberu\Ecommerce\Recommendations\Api\Http\Failure;
use Liberu\Ecommerce\Recommendations\Api\Http\Scope;

/** The body every unreachable reference gets, whatever made it unreachable. */
function notFoundBody(): array
{
    return Failure::body(
        Failure::NOT_FOUND['code'],
        Failure::NOT_FOUND['message'],
        Failure::NOT_FOUND['resubmittable'],
    );
}

/*
 * Two wrong answers must be indistinguishable. A 404 that differed from a 403
 * would publish the existence of the row, and a 404 whose body differed would
 * publish it just as loudly.
 */
it('answers another merchant\'s placement exactly as it answers one nobody served', function () {
    $mine = operator();
    $theirs = operator('merchant-b');

    $placement = serve($theirs, ['anchor_ref' => 'sku-a']);

    $foreign = $this->actingAs($mine)->getJson(api("placements/{$placement['id']}"));
    $absent = $this->actingAs($mine)->getJson(api('placements/999999'));
    $nonsense = $this->actingAs($mine)->getJson(api('placements/not-a-number'));

    foreach ([$foreign, $absent, $nonsense] as $response) {
        $response->assertStatus(404)->assertExactJson(notFoundBody());
    }
});

/*
 * There is no cross-store recommendation and no global trending. The refusal is
 * computed per merchant too, so a merchant with nothing of their own reports
 * their own empty state rather than borrowing somebody else's populated one.
 */
it('keeps one merchant\'s signals out of another merchant\'s placement', function () {
    $mine = operator();
    $theirs = operator('merchant-b');

    coPurchases($theirs);
    generate($theirs);
    generate($mine);

    expect(serve($mine, ['anchor_ref' => 'sku-a']))
        ->toMatchArray(['returned' => 0, 'refusal' => 'no_signal_source_bound'])
        ->and(serve($theirs, ['anchor_ref' => 'sku-a'])['returned'])->toBe(1);
});

/*
 * The shopper's side of the same rule. Another shopper's placement, a placement
 * served to nobody, another merchant's, and one nobody ever served are one
 * answer with one body.
 */
it('answers every placement a shopper cannot reach identically', function () {
    $operator = operator();
    $shopper = actor([Scope::READ]);

    $someoneElse = serve($operator, ['subject_ref' => 'a-stranger']);
    $anonymous = serve($operator, ['anchor_ref' => 'sku-a']);
    $foreign = serve(operator('merchant-b'), ['subject_ref' => subjectOf($shopper)]);

    foreach ([$someoneElse['id'], $anonymous['id'], $foreign['id'], 999999] as $id) {
        $this->actingAs($shopper)->getJson(api("my-placements/{$id}"))
            ->assertStatus(404)
            ->assertExactJson(notFoundBody());
    }
});

it('lets a shopper read the placement that was actually served to them', function () {
    $operator = operator();
    $shopper = actor([Scope::READ]);

    $placement = serve($operator, ['subject_ref' => subjectOf($shopper)]);

    $this->actingAs($shopper)->getJson(api("my-placements/{$placement['id']}"))
        ->assertOk()
        ->assertExactJson(['data' => $placement]);
});

it('does not let an operating credential read a shopper route or the reverse', function () {
    $operator = operator();
    $shopper = actor([Scope::READ]);

    $placement = serve($operator, ['subject_ref' => subjectOf($shopper)]);

    $this->actingAs($operator)->getJson(api("my-placements/{$placement['id']}"))
        ->assertStatus(403)
        ->assertJsonPath('error.code', 'insufficient_scope');

    $this->actingAs($shopper)->getJson(api("placements/{$placement['id']}"))
        ->assertStatus(403)
        ->assertJsonPath('error.code', 'insufficient_scope');
});
