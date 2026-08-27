<?php

declare(strict_types=1);

use Liberu\Ecommerce\Recommendations\Api\Http\Failure;
use Liberu\Ecommerce\Recommendations\Enums\RefusalReason;
use Liberu\Ecommerce\Recommendations\Exceptions\AffinityHistoryIsAppendOnly;
use Liberu\Ecommerce\Recommendations\Exceptions\ScoreOutOfRange;

/**
 * Every concrete exception the domain publishes, written out by hand.
 *
 * A scan of the directory would quietly cover a new one, and covering it is the
 * opposite of the point. `RecommendationsException` is the abstract base and is
 * the only exclusion: mapping it would swallow every future exception into one
 * status.
 *
 * @return list<class-string>
 */
function domainExceptions(): array
{
    return [AffinityHistoryIsAppendOnly::class, ScoreOutOfRange::class];
}

/**
 * Both tables, keyed by something a failure message can name.
 *
 * @return array<string, array{status: int, code: string, message: string, resubmittable: bool}>
 */
function allMappings(): array
{
    $mappings = Failure::exceptions();

    foreach (RefusalReason::cases() as $reason) {
        $mappings[$reason->name] = Failure::refusal($reason);
    }

    return $mappings;
}

it('names only exception classes that actually exist', function () {
    $classes = [...domainExceptions(), 'Liberu\\Ecommerce\\Recommendations\\Exceptions\\RecommendationsException'];

    foreach ($classes as $class) {
        expect(class_exists($class))->toBeTrue("[{$class}] does not autoload.");
    }
});

it('maps every exception the domain publishes, and exactly two of them', function () {
    $unmapped = array_values(array_diff(domainExceptions(), array_keys(Failure::exceptions())));
    $unknown = array_values(array_diff(array_keys(Failure::exceptions()), domainExceptions()));

    expect($unmapped)->toBe([])
        ->and($unknown)->toBe([])
        ->and(domainExceptions())->toHaveCount(2);
});

it('never maps the abstract base, which would swallow every future exception', function () {
    expect(array_keys(Failure::exceptions()))
        ->not->toContain('Liberu\\Ecommerce\\Recommendations\\Exceptions\\RecommendationsException');
});

/*
 * The domain's refusal is the caller's error code. A reason added to the domain
 * fails `Failure::refusal()`'s match at analysis time rather than arriving as a
 * 500.
 */
it('answers every refusal the domain can return', function () {
    expect(RefusalReason::cases())->toHaveCount(14);

    foreach (RefusalReason::cases() as $reason) {
        $mapping = Failure::refusal($reason);

        expect($mapping['message'])->toBeString()->not->toBe('')
            ->and($mapping['status'])->toBeGreaterThanOrEqual(400)
            ->and($mapping['status'])->toBeLessThan(600);
    }
});

/*
 * The code is the domain's own name for the decision, with exactly one
 * exception. A custody refusal published under its own name would say the row
 * exists, which is the disclosure the shared 404 was chosen to avoid — see the
 * "two wrong answers must be indistinguishable" rule, applied to a status code.
 */
it('publishes the domain\'s own name for every refusal except the custody one', function () {
    foreach (RefusalReason::cases() as $reason) {
        $code = Failure::refusal($reason)['code'];

        $reason === RefusalReason::NotThisTenants
            ? expect($code)->toBe('not_found')
            : expect($code)->toBe($reason->value);
    }
});

it('classifies every mapping as resubmittable or spent', function () {
    foreach (allMappings() as $key => $mapping) {
        expect($mapping)->toHaveKeys(['status', 'code', 'message', 'resubmittable'], $key)
            ->and($mapping['resubmittable'])->toBeBool();
    }
});

/*
 * Resubmittable means the identical request could succeed later, which is only
 * ever a correctable input (422) or a seam or setting this deployment has not
 * supplied (503). Nothing else changes on its own.
 */
it('never calls a failure resubmittable unless the same request could succeed', function () {
    foreach (allMappings() as $key => $mapping) {
        if ($mapping['resubmittable']) {
            expect($mapping['status'])->toBeIn([422, 503], $key);
        }
    }
});

/*
 * Seven reasons never become a status: the domain wrote a row before it refused,
 * and the refusal travels on the 200 as part of what that row says. They are
 * mapped anyway so a route that grew a path to one could not answer 500.
 *
 * `NoSignalSourceBound` is on both sides. It ends an ingestion, which writes
 * nothing, and it annotates a placement, which was written before it was
 * returned. That is the whole rule in one enum case.
 */
it('names the refusals that reach a caller on a 200 rather than as a status', function () {
    $carried = array_map(static fn (RefusalReason $reason): string => $reason->value, Failure::carriedOnSuccess());

    sort($carried);

    expect($carried)->toBe([
        'all_candidates_excluded',
        'manual_is_not_generated',
        'no_affinities_for_anchor',
        'no_catalogue_reader_bound',
        'no_generation_run',
        'no_signal_source_bound',
        'no_signals_recorded',
    ]);

    foreach (Failure::carriedOnSuccess() as $reason) {
        expect(RefusalReason::cases())->toContain($reason);
    }
});

/*
 * Nothing in this domain is transient. There is no rate limit of its own and no
 * in-flight claim to wait out, so there is no 429, no 423, and no message
 * inviting somebody to wait. A courtesy retry prompt on a permanent refusal is a
 * lie the surface tells on the domain's behalf.
 */
it('never invites a wait, because nothing here is transient', function () {
    foreach (allMappings() as $key => $mapping) {
        expect($mapping['status'])->not->toBe(429, $key)
            ->and($mapping['status'])->not->toBe(423, $key);

        expect(strtolower($mapping['message']))->not->toContain('try again')
            ->not->toContain('shortly')
            ->not->toContain('temporar')
            ->not->toContain('in a moment');
    }

    expect(file_get_contents(dirname(__DIR__, 2).'/src/Http/Controllers/Controller.php'))
        ->not->toContain('Retry'.'-After');
});

/*
 * No 403 in either table. A 403 for a reference belonging to somebody else
 * confirms it exists, which is the disclosure the 404 was chosen to avoid. The
 * four 403s this surface emits are about the credential itself and are built in
 * the base controller.
 */
it('maps nothing to a 403 that could confirm a record exists', function () {
    foreach (allMappings() as $key => $mapping) {
        expect($mapping['status'])->not->toBe(403, $key);
    }
});

it('answers every unreachable reference identically', function () {
    $notFound = array_values(array_filter(allMappings(), static fn (array $m): bool => $m['status'] === 404));

    expect($notFound)->toHaveCount(1)
        ->and($notFound[0])->toBe(Failure::NOT_FOUND)
        ->and($notFound[0]['resubmittable'])->toBeFalse();

    foreach (['placement', 'affinity', 'signal', 'merchant', 'shopper'] as $tell) {
        expect(strtolower($notFound[0]['message']))->not->toContain($tell);
    }
});

/*
 * `AffinityHistoryIsAppendOnly` is mapped and cannot currently be raised through
 * this surface, because no route asks an affinity event to change. It is mapped
 * so that one appearing could not arrive as a 500.
 */
it('maps the append-only exception even though no route can reach it', function () {
    $mapping = Failure::for(AffinityHistoryIsAppendOnly::onUpdate());

    expect($mapping)->not->toBeNull()
        ->and($mapping['status'])->toBe(409)
        ->and($mapping['code'])->toBe('affinity_history_is_append_only');
});

it('renders no domain exception message to a caller', function () {
    foreach (glob(dirname(__DIR__, 2).'/src/Http/Controllers/*.php') ?: [] as $file) {
        expect(php_strip_whitespace((string) $file))->not->toContain('getMessage()');
    }
});

it('lets an unmapped throwable bubble rather than dressing it as a 4xx', function () {
    expect(Failure::for(new LogicException('something nobody planned for')))->toBeNull();
});

it('shapes every error body the same way', function () {
    expect(Failure::body('a_code', 'A message.', true))
        ->toBe(['error' => ['code' => 'a_code', 'message' => 'A message.', 'resubmittable' => true]]);
});
