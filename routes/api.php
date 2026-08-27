<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Liberu\Ecommerce\Recommendations\Api\Http\Controllers\AffinityController;
use Liberu\Ecommerce\Recommendations\Api\Http\Controllers\MyPlacementController;
use Liberu\Ecommerce\Recommendations\Api\Http\Controllers\PlacementController;
use Liberu\Ecommerce\Recommendations\Api\Http\Controllers\PrivacyController;
use Liberu\Ecommerce\Recommendations\Api\Http\Controllers\SignalController;

/*
 * Ten endpoints, GET and POST only.
 *
 * Nothing this module stores is edited. A claim is retracted by the next
 * successful run for its strategy, which supersedes it and appends an audit row;
 * a placement is a record of something that happened; a signal leaves by
 * retention or by erasure. So there is no PUT and no PATCH.
 *
 * There is no DELETE either, and that one is an absence rather than a principle:
 * the domain's `WithdrawAffinity` takes an Eloquent model, which an `-api`
 * adapter may not import, and there is no query that finds one from a reference.
 * Recorded in `docs/adoption.md` as a gap.
 *
 * The merchant appears in no path, no query string and no body. It is derived
 * from the credential in the base controller, once. The *shopper* does arrive in
 * a body, because the cause of a signal is outside this module and the module
 * never asks a session who the shopper was — so the split is by route: an
 * operating ability may name a subject, and the self-only one below may not,
 * enforced in `Controller::namedSubject()` rather than by review.
 *
 * Nothing is bound as a route model. Type-hinting a domain model in a route
 * signature would fetch the row before custody was asserted, which is the one
 * way this surface could answer 403 where it must answer 404.
 */

Route::post('signals', [SignalController::class, 'store'])->name('signals.store');
Route::post('ingestions', [SignalController::class, 'ingest'])->name('ingestions.store');

Route::post('affinities', [AffinityController::class, 'store'])->name('affinities.store');
Route::post('generation-runs', [AffinityController::class, 'generate'])->name('generation-runs.store');

Route::post('placements', [PlacementController::class, 'store'])->name('placements.store');
Route::get('placements/{placement}', [PlacementController::class, 'show'])->name('placements.show');

/*
 * The shopper's own, split from the merchant's by route rather than by a branch
 * inside one. Under `recommendations:read` the subject is the credential holder
 * and cannot be named at all.
 */
Route::get('my-placements/{placement}', [MyPlacementController::class, 'show'])->name('my-placements.show');

/*
 * All three reach past the merchant: export and erasure are person-wide across
 * every tenant, and pruning takes no tenant at all.
 * `recommendations:platform-privacy` is not a merchant's ability.
 */
Route::post('subject-records', [PrivacyController::class, 'export'])->name('subject-records.store');
Route::post('erasures', [PrivacyController::class, 'erase'])->name('erasures.store');
Route::post('signal-prunings', [PrivacyController::class, 'prune'])->name('signal-prunings.store');
