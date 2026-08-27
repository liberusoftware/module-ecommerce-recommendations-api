<?php

declare(strict_types=1);

namespace Liberu\Ecommerce\Recommendations\Api\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Liberu\Ecommerce\Recommendations\Actions\RecordManualAffinity;
use Liberu\Ecommerce\Recommendations\Actions\RunGeneration;
use Liberu\Ecommerce\Recommendations\Api\Http\Present;
use Liberu\Ecommerce\Recommendations\Api\Http\Scope;
use Liberu\Ecommerce\Recommendations\Enums\Strategy;

/**
 * What the module claims, curated and computed.
 *
 * **There is no update route and no delete route.** A computed claim is
 * retracted by the next successful run for its strategy, which supersedes it and
 * appends an audit row; nothing on this surface edits one. Withdrawing a claim
 * by hand is absent for a different reason — the domain's `WithdrawAffinity`
 * takes an Eloquent model, which an `-api` adapter may not reach for. It is
 * recorded as a gap in `docs/adoption.md` rather than improvised here.
 */
final class AffinityController extends Controller
{
    /** @var array<string, string> */
    protected array $scopes = [
        'store' => Scope::OPERATE,
        'generate' => Scope::OPERATE,
    ];

    /**
     * Curate one claim by hand.
     *
     * `score` is validated as a number and nothing more: that it must be a ratio
     * in [0, 1] is the domain's rule, and it reaches a caller under the domain's
     * own name rather than as this surface's opinion about arithmetic.
     *
     * Both references must be named. The domain refuses an anchorless manual
     * claim, so a merchandiser cannot curate an unanchored slot by hand —
     * recorded as a gap in `docs/adoption.md`, not worked around here.
     */
    public function store(Request $request, RecordManualAffinity $record): JsonResponse
    {
        $input = $this->validated($request, [
            'from_ref' => ['present', 'nullable', 'string', 'max:255'],
            'to_ref' => ['present', 'nullable', 'string', 'max:255'],
            'score' => ['nullable', 'numeric'],
        ]);

        return $this->answer($record(
            $this->tenantId(),
            $this->asString($input['from_ref'] ?? null),
            $this->asString($input['to_ref'] ?? null),
            $this->asFloat($input['score'] ?? null, 1.0),
        ));
    }

    /**
     * Run one strategy over one window, and report what it did.
     *
     * **200 whatever the outcome, because the run row is written either way.**
     * A failed run has an id an operator can audit, and answering 4xx would
     * discard it. The failure is a field, and `withheld_below_floor` is on every
     * answer so the anonymity floor is visible working rather than inferred from
     * an empty table.
     */
    public function generate(Request $request, RunGeneration $run): JsonResponse
    {
        $input = $this->validated($request, [
            'strategy' => ['required', Rule::enum(Strategy::class)],
            'window_days' => ['nullable', 'integer', 'min:1', 'max:65535'],
        ]);

        return new JsonResponse(['data' => Present::run($run(
            $this->tenantId(),
            Strategy::from($this->asString($input['strategy'])),
            $this->asInt($input['window_days'] ?? null, 30),
        ))]);
    }
}
