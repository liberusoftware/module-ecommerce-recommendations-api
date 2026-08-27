<?php

declare(strict_types=1);

namespace Liberu\Ecommerce\Recommendations\Api\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Liberu\Ecommerce\Recommendations\Api\Http\Present;
use Liberu\Ecommerce\Recommendations\Api\Http\Scope;
use Liberu\Ecommerce\Recommendations\Queries\ExplainPlacement;

/**
 * A shopper reading why they were shown what they were shown.
 *
 * The subject is the credential holder's and is never read from a request here;
 * the base controller refuses a caller-supplied subject under this ability
 * anyway, so an endpoint that grew one would fail rather than quietly widen.
 *
 * A placement belonging to another merchant, one belonging to another shopper,
 * one served to nobody at all, and an id nobody ever served are one answer: 404.
 * Anything else publishes which of them it was.
 */
final class MyPlacementController extends Controller
{
    /** @var array<string, string> */
    protected array $scopes = [
        'show' => Scope::READ,
    ];

    public function show(string $placement, ExplainPlacement $explain): JsonResponse
    {
        $found = $explain($this->tenantId(), $this->asInt($placement, 0));

        // The tenant half of custody is the domain's, in `ExplainPlacement`. The
        // subject half is restated here because `CustodyPolicy::subjectMayRead()`
        // takes an Eloquent model — recorded as a gap in `docs/adoption.md`.
        if ($found === null || $found->subjectRef === '' || $found->subjectRef !== $this->subjectRef()) {
            return $this->notFound();
        }

        return new JsonResponse(['data' => Present::placement($found)]);
    }
}
