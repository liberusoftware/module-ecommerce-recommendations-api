<?php

declare(strict_types=1);

namespace Liberu\Ecommerce\Recommendations\Api\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Liberu\Ecommerce\Recommendations\Actions\IngestSignals;
use Liberu\Ecommerce\Recommendations\Actions\RecordSignal;
use Liberu\Ecommerce\Recommendations\Api\Http\Present;
use Liberu\Ecommerce\Recommendations\Api\Http\Scope;
use Liberu\Ecommerce\Recommendations\Data\Interaction;
use Liberu\Ecommerce\Recommendations\Enums\SignalKind;

/**
 * Interactions in, one at a time or pulled from the bound source.
 *
 * **No session is invented and none is read.** The shopper is whatever
 * `subject_ref` the caller sends, and a signal with none is not an error — it is
 * a popularity input. `occurred_at` is required for the same reason: a module
 * that stamps "now" on a signal it was told about later has quietly mistimed
 * every generation window that reads it.
 */
final class SignalController extends Controller
{
    /** @var array<string, string> */
    protected array $scopes = [
        'store' => Scope::OPERATE,
        'ingest' => Scope::OPERATE,
    ];

    /**
     * Record one interaction.
     *
     * The natural key is `(merchant, subject, source_ref)`, arbitrated by a
     * unique index, so a repeat answers `already_recorded` with the id already
     * written. There is no idempotency key here and no need of one.
     *
     * `present, nullable` rather than `required` on the two references: an
     * empty one is the domain's refusal to make, under the domain's own name,
     * rather than this surface's opinion about what a reference is. The host's
     * `ConvertEmptyStringsToNull` is why `nullable` is there and not an oversight.
     */
    public function store(Request $request, RecordSignal $record): JsonResponse
    {
        $input = $this->validated($request, [
            'product_ref' => ['present', 'nullable', 'string', 'max:255'],
            'kind' => ['required', Rule::enum(SignalKind::class)],
            'source_ref' => ['present', 'nullable', 'string', 'max:255'],
            'occurred_at' => ['required', 'date'],
            'subject_ref' => ['nullable', 'string', 'max:255'],
            'group_ref' => ['nullable', 'string', 'max:255'],
        ]);

        return $this->answer($record($this->tenantId(), new Interaction(
            $this->asString($input['product_ref'] ?? null),
            SignalKind::from($this->asString($input['kind'])),
            $this->asString($input['source_ref'] ?? null),
            Carbon::parse($this->asString($input['occurred_at'])),
            $this->namedSubject($input),
            $this->asString($input['group_ref'] ?? null),
        )));
    }

    /**
     * Pull a window of interactions from whatever the host bound.
     *
     * With nothing bound this answers 503 by name, having written nothing. That
     * is the one refusal on this surface that also appears as a field on a
     * successful placement, and the difference is whether a row was written.
     */
    public function ingest(Request $request, IngestSignals $ingest): JsonResponse
    {
        $input = $this->validated($request, [
            'since' => ['required', 'date'],
            'until' => ['required', 'date', 'after_or_equal:since'],
        ]);

        $report = $ingest(
            $this->tenantId(),
            Carbon::parse($this->asString($input['since'])),
            Carbon::parse($this->asString($input['until'])),
        );

        return $report->refusal === null
            ? new JsonResponse(['data' => Present::ingest($report)])
            : $this->refused($report->refusal);
    }
}
