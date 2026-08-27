<?php

declare(strict_types=1);

namespace Liberu\Ecommerce\Recommendations\Api\Http;

use Liberu\Ecommerce\Recommendations\Enums\RefusalReason;
use Liberu\Ecommerce\Recommendations\Exceptions\AffinityHistoryIsAppendOnly;
use Liberu\Ecommerce\Recommendations\Exceptions\ScoreOutOfRange;
use Throwable;

/**
 * Every way a request to this surface can fail, in one place.
 *
 * Two tables, because the domain refuses in two ways. An exception is a
 * condition the caller had no business reaching; a `RefusalReason` is a decision
 * the domain made and returned. The refusal table is a `match` over the enum
 * rather than an array, so a reason added to the domain fails static analysis
 * here instead of arriving as a 500.
 *
 * **Seven reasons in that table never become a status.** They reach a caller as
 * a field on a 200, because the domain wrote a row before it refused and the
 * refusal is part of what that row says — see `docs/domain.md` §2. They are
 * mapped anyway, so a route that grew a path to one could not answer 500.
 *
 * `NotThisTenants` is the one entry whose code is not its own name. A custody
 * refusal published under its own name says the row exists, which is the
 * disclosure the shared 404 was chosen to avoid.
 */
final class Failure
{
    /** @var array{status: int, code: string, message: string, resubmittable: bool} */
    public const NOT_FOUND = [
        'status' => 404,
        'code' => 'not_found',
        'message' => 'No such record exists for this credential.',
        'resubmittable' => false,
    ];

    /** @var array<class-string, array{status: int, code: string, message: string, resubmittable: bool}> */
    private const EXCEPTIONS = [
        ScoreOutOfRange::class => [
            'status' => 422,
            'code' => 'score_out_of_range',
            'message' => 'A score is a ratio between 0 and 1 that its strategy can defend, never a count. Nothing was written.',
            'resubmittable' => true,
        ],
        AffinityHistoryIsAppendOnly::class => [
            'status' => 409,
            'code' => 'affinity_history_is_append_only',
            'message' => 'An affinity\'s history is written once. A claim is retracted by superseding it, which appends.',
            'resubmittable' => false,
        ],
    ];

    /** @return array<class-string, array{status: int, code: string, message: string, resubmittable: bool}> */
    public static function exceptions(): array
    {
        return self::EXCEPTIONS;
    }

    /**
     * The mapping for a thrown exception, or null if this surface does not own it.
     *
     * An unowned throwable bubbles to the application handler as a 500. A
     * catch-all would dress a defect as a plausible 4xx.
     *
     * @return array{status: int, code: string, message: string, resubmittable: bool}|null
     */
    public static function for(Throwable $exception): ?array
    {
        foreach (self::EXCEPTIONS as $class => $mapping) {
            if ($exception instanceof $class) {
                return $mapping;
            }
        }

        return null;
    }

    /** @return array{status: int, code: string, message: string, resubmittable: bool} */
    public static function refusal(RefusalReason $reason): array
    {
        return match ($reason) {
            RefusalReason::NoSignalSourceBound => self::entry(503, $reason, 'This deployment has bound no signal source, so there is nothing to draw interactions from. Nothing was ingested.', true),
            RefusalReason::NoCatalogueReaderBound => self::entry(503, $reason, 'This deployment has bound no catalogue reader, and content similarity is a statement about the catalogue.', true),
            RefusalReason::NoSignalsRecorded => self::entry(409, $reason, 'No interaction has ever been recorded for this merchant, so there is nothing for a strategy to infer from.', false),
            RefusalReason::NoGenerationRun => self::entry(409, $reason, 'Interactions have been recorded and no generation run has turned them into claims yet.', false),
            RefusalReason::NoAffinitiesForAnchor => self::entry(409, $reason, 'Generation has run and no active claim names this anchor. There is no fallback to popularity: ask for popularity by omitting the anchor.', false),
            RefusalReason::AllCandidatesExcluded => self::entry(409, $reason, 'Every candidate read for this slot was excluded. The exclusion counts say by what.', false),
            RefusalReason::ManualIsNotGenerated => self::entry(422, $reason, 'A manual affinity is curated rather than computed, so there is no generation run for it. Record one instead.', true),
            RefusalReason::RunAlreadyFinished => self::entry(409, $reason, 'That generation run has already reached an outcome and will not be moved out of it.', false),
            RefusalReason::RetentionWindowUnknown => self::entry(503, $reason, 'This deployment has configured no retention window. Unknown is not zero, so nothing was pruned.', true),
            RefusalReason::SubjectReferenceRequired => self::entry(422, $reason, 'That operation acts on one person and this call named nobody.', true),
            RefusalReason::AnchorRequired => self::entry(422, $reason, 'A manual affinity names the product it is claimed from and the product it is claimed to.', true),
            RefusalReason::AnchorRecommendsItself => self::entry(422, $reason, 'A product is not a recommendation for itself.', true),
            RefusalReason::ProductReferenceRequired => self::entry(422, $reason, 'A signal names the product it is about and the occurrence it came from.', true),

            // The one code that is not the reason's own name. See the class docblock.
            RefusalReason::NotThisTenants => self::NOT_FOUND,
        };
    }

    /**
     * The reasons that reach a caller on a 200 rather than as a status.
     *
     * Written out rather than derived, because the point of the list is that
     * somebody decided each one. `NoSignalSourceBound` is on both lists: it ends
     * an ingestion, which writes nothing, and it annotates a placement, which
     * was written before it was returned.
     *
     * @return list<RefusalReason>
     */
    public static function carriedOnSuccess(): array
    {
        return [
            RefusalReason::NoSignalSourceBound,
            RefusalReason::NoCatalogueReaderBound,
            RefusalReason::NoSignalsRecorded,
            RefusalReason::NoGenerationRun,
            RefusalReason::NoAffinitiesForAnchor,
            RefusalReason::AllCandidatesExcluded,
            RefusalReason::ManualIsNotGenerated,
        ];
    }

    /** @return array{error: array{code: string, message: string, resubmittable: bool}} */
    public static function body(string $code, string $message, bool $resubmittable): array
    {
        return ['error' => ['code' => $code, 'message' => $message, 'resubmittable' => $resubmittable]];
    }

    /** @return array{status: int, code: string, message: string, resubmittable: bool} */
    private static function entry(int $status, RefusalReason $reason, string $message, bool $resubmittable): array
    {
        return ['status' => $status, 'code' => $reason->value, 'message' => $message, 'resubmittable' => $resubmittable];
    }
}
