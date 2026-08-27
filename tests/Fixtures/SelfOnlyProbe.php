<?php

declare(strict_types=1);

namespace Liberu\Ecommerce\Recommendations\Api\Tests\Fixtures;

use Illuminate\Http\JsonResponse;
use Liberu\Ecommerce\Recommendations\Api\Http\Controllers\Controller;
use Liberu\Ecommerce\Recommendations\Api\Http\Scope;
use RuntimeException;

/**
 * A controller that does the three things the base class guards against.
 *
 * It exists so the guards are asserted rather than assumed. No route in this
 * package reaches it.
 */
final class SelfOnlyProbe extends Controller
{
    /** @var array<string, string> */
    protected array $scopes = [
        'probe' => Scope::READ,
        'explode' => Scope::READ,
    ];

    /** Reads a caller-supplied subject under a self-only ability. */
    public function probe(): JsonResponse
    {
        return new JsonResponse(['subject' => $this->namedSubject(['subject_ref' => 'somebody-else'])]);
    }

    /** Throws something this surface does not own, which must bubble rather than become a 4xx. */
    public function explode(): JsonResponse
    {
        throw new RuntimeException('something nobody planned for');
    }

    /** Deliberately absent from the scope map: an unanswered authorization question is not a yes. */
    public function nothing(): JsonResponse
    {
        return new JsonResponse([]);
    }
}
