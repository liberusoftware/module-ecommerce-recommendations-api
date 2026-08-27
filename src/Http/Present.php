<?php

declare(strict_types=1);

namespace Liberu\Ecommerce\Recommendations\Api\Http;

use Liberu\Ecommerce\Recommendations\Data\Candidate;
use Liberu\Ecommerce\Recommendations\Data\ForgetReport;
use Liberu\Ecommerce\Recommendations\Data\IngestReport;
use Liberu\Ecommerce\Recommendations\Data\Outcome;
use Liberu\Ecommerce\Recommendations\Data\Placement;
use Liberu\Ecommerce\Recommendations\Data\PruneReport;
use Liberu\Ecommerce\Recommendations\Data\RunReport;
use Liberu\Ecommerce\Recommendations\Data\SubjectRecord;

/**
 * The only place a domain object becomes JSON.
 *
 * Everything here takes a `Data\` object. Nothing takes an Eloquent model and
 * nothing reads an attribute by name, so this package depends on what the domain
 * publishes rather than on how it stores it.
 *
 * The merchant never leaves, because it is derived from the credential and
 * echoing it back reads as though a caller could have chosen it. The two
 * platform-privacy payloads are the stated exception: they are person-wide
 * across tenants and a caller cannot act on a row that will not say whose it is.
 */
final class Present
{
    /**
     * A placement, and why it is what it is.
     *
     * The explanation is not decoration and not a debug flag. An empty `entries`
     * with no `refusal` would be the host defect this module replaces: silence
     * and absence reading identically. Every empty placement names the
     * precondition that failed, and every removed candidate is published with
     * the reason it was removed, so "asked for ten, given four" has an answer in
     * the payload rather than in a log.
     *
     * @return array<string, mixed>
     */
    public static function placement(Placement $placement): array
    {
        return [
            'id' => $placement->id,
            'slot' => $placement->slot,
            'anchor_ref' => $placement->anchorRef,
            'subject_ref' => $placement->subjectRef,
            'requested' => $placement->requested,
            'returned' => count($placement->shown),
            'seed' => $placement->seed,
            'refusal' => $placement->refusal?->value,
            'entries' => array_map(
                static fn (int $index, Candidate $candidate): array => self::candidate($candidate) + ['position' => $index + 1],
                array_keys($placement->shown),
                $placement->shown,
            ),
            'excluded' => array_map(
                static fn (Candidate $candidate): array => self::candidate($candidate) + ['excluded_for' => $candidate->excludedFor?->value],
                $placement->excluded,
            ),
            'explanation' => [
                'candidates_examined' => $placement->candidatesExamined,
                'catalogue_checked' => $placement->catalogueChecked,
                'cart_checked' => $placement->cartChecked,
                'by_strategy' => $placement->strategyCounts(),
                'exclusions' => $placement->exclusionCounts(),
            ],
        ];
    }

    /**
     * A generation run, succeeded or failed, always with its anonymity floor.
     *
     * `withheld_below_floor` is the floor working. An operator who cannot see it
     * has to infer a conservative default from an empty affinity table, which is
     * the same inference this module exists to make unnecessary.
     *
     * @return array<string, mixed>
     */
    public static function run(RunReport $report): array
    {
        return [
            'id' => $report->runId,
            'strategy' => $report->strategy->value,
            'state' => $report->state->value,
            'window_days' => $report->windowDays,
            'candidates_in' => $report->candidatesIn,
            'asserted' => $report->asserted,
            'superseded' => $report->superseded,
            'withheld_below_floor' => $report->withheldBelowFloor,
            'k_anonymity_floor' => $report->kAnonymityFloor,
            'failure' => $report->failure?->value,
        ];
    }

    /** @return array<string, mixed> */
    public static function ingest(IngestReport $report): array
    {
        return [
            'offered' => $report->offered,
            'recorded' => $report->recorded,
            'already_recorded' => $report->alreadyRecorded,
            'refused_refs' => $report->refusedRefs,
        ];
    }

    /**
     * What retention deleted, and how much it cannot reach.
     *
     * `unbounded` counts subject-keyed signals written while no window was
     * configured. They carry no `retain_until` and pruning will never take them,
     * which is a standing fact rather than an error.
     *
     * @return array<string, mixed>
     */
    public static function prune(PruneReport $report): array
    {
        return ['deleted' => $report->deleted, 'unbounded' => $report->unbounded];
    }

    /** @return array<string, mixed> */
    public static function outcome(Outcome $outcome): array
    {
        return ['recording' => $outcome->recording->value, 'id' => $outcome->id];
    }

    /**
     * One person's signals and placements, across every tenant, tenant on each.
     *
     * The domain builds both arrays; this hands them on untouched. Reshaping a
     * subject-access answer in a transport is how a field goes missing.
     *
     * @return array<string, mixed>
     */
    public static function subjectRecord(SubjectRecord $record): array
    {
        return [
            'subject_ref' => $record->subjectRef,
            'signals' => $record->signals,
            'placements' => $record->placements,
        ];
    }

    /**
     * What erasure removed, and what it deliberately kept.
     *
     * `affinities_retained` is on the face of the answer because the asymmetry
     * is the domain's most questionable decision and hiding it would not make it
     * less so. An affinity is a claim about a pair of products, held anonymous by
     * the generation floor.
     *
     * @return array<string, mixed>
     */
    public static function forgetReport(ForgetReport $report): array
    {
        return [
            'subject_ref' => $report->subjectRef,
            'signals_deleted' => $report->signalsDeleted,
            'placements_deleted' => $report->placementsDeleted,
            'affinities_retained' => $report->affinitiesRetained,
        ];
    }

    /** @return array<string, mixed> */
    private static function candidate(Candidate $candidate): array
    {
        return [
            'product_ref' => $candidate->productRef,
            'strategy' => $candidate->strategy->value,
            'raw_score' => $candidate->rawScore,
            'normalised_score' => $candidate->normalisedScore,
            'evidence_count' => $candidate->evidenceCount,
        ];
    }
}
