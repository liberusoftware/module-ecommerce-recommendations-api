<?php

declare(strict_types=1);

namespace Liberu\Ecommerce\Recommendations\Api\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Liberu\Ecommerce\Recommendations\Actions\ServePlacement;
use Liberu\Ecommerce\Recommendations\Api\Http\Present;
use Liberu\Ecommerce\Recommendations\Api\Http\Scope;
use Liberu\Ecommerce\Recommendations\Queries\ExplainPlacement;

/**
 * The slot a surface asked to fill, and everything about why it was filled that way.
 *
 * **Serving is a POST because it writes.** The placement is recorded before it
 * is returned, so the id in the response addresses the same row an operator
 * audits later — one explanation, not two that can disagree.
 *
 * **An empty placement is a 200 that says why it is empty.** That is the whole
 * reason this package exists in the shape it does: a recommender's failure mode
 * is silence, and an empty array with a 200 makes "no signal source is bound",
 * "nothing has ever been recorded", "the generator has never run", "no claim
 * names this anchor" and "every candidate was excluded" into one indistinguishable
 * answer. Each is named on the wire, and the exclusion counts say what was
 * removed and by what.
 */
final class PlacementController extends Controller
{
    /** @var array<string, string> */
    protected array $scopes = [
        'store' => Scope::OPERATE,
        'show' => Scope::OPERATE,
    ];

    /**
     * Serve a slot.
     *
     * `limit` is refused above 100 rather than clamped: a surface that asked for
     * a thousand and silently got a hundred cannot tell that from a catalogue
     * with a hundred candidates in it.
     *
     * `seed` is the only source of variety, and it is stored on the placement,
     * so the same request answers the same way twice.
     */
    public function store(Request $request, ServePlacement $serve): JsonResponse
    {
        $input = $this->validated($request, [
            'slot' => ['required', 'string', 'max:255'],
            'anchor_ref' => ['nullable', 'string', 'max:255'],
            'subject_ref' => ['nullable', 'string', 'max:255'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
            'seed' => ['nullable', 'integer'],
        ]);

        return new JsonResponse(['data' => Present::placement($serve(
            $this->tenantId(),
            $this->asString($input['slot']),
            $this->asString($input['anchor_ref'] ?? null),
            $this->namedSubject($input),
            $this->asInt($input['limit'] ?? null, 10),
            $this->nullableInt($input['seed'] ?? null),
        ))]);
    }

    /** What this merchant was served, replayed from the row rather than recomputed. */
    public function show(string $placement, ExplainPlacement $explain): JsonResponse
    {
        $found = $explain($this->tenantId(), $this->asInt($placement, 0));

        return $found === null
            ? $this->notFound()
            : new JsonResponse(['data' => Present::placement($found)]);
    }
}
