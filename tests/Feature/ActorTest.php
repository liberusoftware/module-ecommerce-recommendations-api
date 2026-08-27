<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Route;
use Liberu\Ecommerce\Recommendations\Api\Http\Scope;
use Liberu\Ecommerce\Recommendations\Api\Tests\Fixtures\SelfOnlyProbe;

/** The probe hangs off its own paths, so nothing here is part of the published surface. */
beforeEach(function (): void {
    Route::get('probe/named-subject', [SelfOnlyProbe::class, 'probe']);
    Route::get('probe/explode', [SelfOnlyProbe::class, 'explode']);
    Route::get('probe/unscoped', [SelfOnlyProbe::class, 'nothing']);
});

it('refuses an unauthenticated caller before it looks at anything else', function () {
    $this->postJson(api('signals'), [])
        ->assertStatus(401)
        ->assertJsonPath('error.code', 'unauthenticated')
        ->assertJsonPath('error.resubmittable', false);
});

it('refuses a credential that does not carry the ability', function () {
    $this->actingAs(actor())->postJson(api('signals'), [])
        ->assertStatus(403)
        ->assertJsonPath('error.code', 'insufficient_scope');
});

it('refuses a credential attached to no merchant', function () {
    $this->actingAs(actor([Scope::OPERATE], null))->postJson(api('signals'), [])
        ->assertStatus(403)
        ->assertJsonPath('error.code', 'actor_has_no_tenant');
});

/*
 * A host may hold the person on an opaque attribute of its own rather than on
 * the authentication identifier. Both paths are exercised: unconfigured falls
 * back to the identifier, configured reads the named column, and a configured
 * column holding nothing is a credential that resolves to no person.
 */
it('reads the person from the configured attribute when the host names one', function () {
    Config::set('recommendations-api.actor.subject_attribute', 'person_ref');

    $shopper = actor([Scope::READ]);
    $shopper->forceFill(['person_ref' => 'person-77'])->save();

    $operator = operator();
    $operator->forceFill(['person_ref' => 'the-operator'])->save();

    $placement = serve($operator, ['subject_ref' => 'person-77']);

    $this->actingAs($shopper)->getJson(api("my-placements/{$placement['id']}"))
        ->assertOk()
        ->assertJsonPath('data.subject_ref', 'person-77');
});

it('refuses a credential that resolves to no person', function () {
    Config::set('recommendations-api.actor.subject_attribute', 'person_ref');

    $this->actingAs(actor([Scope::OPERATE]))->postJson(api('signals'), [])
        ->assertStatus(403)
        ->assertJsonPath('error.code', 'actor_has_no_subject');
});

/*
 * A method absent from the scope map is refused. An unanswered authorization
 * question is not a yes, and a controller method added without a decision about
 * who may call it is exactly that question left unanswered.
 */
it('refuses an action that publishes no ability at all', function () {
    $this->actingAs(actor())->getJson('probe/unscoped')
        ->assertStatus(403)
        ->assertJsonPath('error.code', 'insufficient_scope');
});

/*
 * The mechanical half of the subject split. A subject legitimately arrives in a
 * body on this surface, so the guard is on the ability rather than on the field:
 * a shopper endpoint that grew a `subject_ref` would fail here rather than
 * quietly start acting on strangers.
 */
it('refuses to read a caller-supplied subject under an ability that acts for the holder', function () {
    $this->withoutExceptionHandling();

    expect(fn () => $this->actingAs(actor())->getJson('probe/named-subject'))
        ->toThrow(LogicException::class, 'may not name a subject');
});

it('lets a throwable it does not own bubble rather than dressing it as a 4xx', function () {
    $this->withoutExceptionHandling();

    expect(fn () => $this->actingAs(actor())->getJson('probe/explode'))
        ->toThrow(RuntimeException::class, 'something nobody planned for');
});

it('answers a validation failure with the fields that failed', function () {
    $this->actingAs(operator())->postJson(api('signals'), ['kind' => 'not-a-kind'])
        ->assertStatus(422)
        ->assertJsonPath('error.code', 'validation_failed')
        ->assertJsonPath('error.resubmittable', true)
        ->assertJsonStructure(['error' => ['fields' => ['product_ref', 'kind', 'source_ref', 'occurred_at']]]);
});
