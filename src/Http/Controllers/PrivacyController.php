<?php

declare(strict_types=1);

namespace Liberu\Ecommerce\Recommendations\Api\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Liberu\Ecommerce\Recommendations\Actions\ForgetSubject;
use Liberu\Ecommerce\Recommendations\Actions\PruneExpiredSignals;
use Liberu\Ecommerce\Recommendations\Api\Http\Present;
use Liberu\Ecommerce\Recommendations\Api\Http\Scope;
use Liberu\Ecommerce\Recommendations\Queries\ExportSubjectRecord;

/**
 * One person's record, the erasure that removes it, and the retention sweep.
 *
 * **All three reach past the merchant, and that is the domain's decision rather
 * than this package's.** Export and erasure walk one person across every tenant;
 * `PruneExpiredSignals` takes no tenant at all and sweeps the deployment. So the
 * ability is `recommendations:platform-privacy`, the tenant on the credential is
 * not consulted by any of the three, and none of them belongs on a storefront
 * credential.
 *
 * Both person-wide calls are POSTs, the export included: a subject reference in
 * a query string is a subject reference in the access log, the referrer and the
 * proxy cache.
 */
final class PrivacyController extends Controller
{
    /** @var array<string, string> */
    protected array $scopes = [
        'export' => Scope::PLATFORM_PRIVACY,
        'erase' => Scope::PLATFORM_PRIVACY,
        'prune' => Scope::PLATFORM_PRIVACY,
    ];

    /**
     * Somebody with nothing here gets empty lists rather than a 404. "We hold
     * nothing about that person" is the answer a privacy request needs.
     */
    public function export(Request $request, ExportSubjectRecord $export): JsonResponse
    {
        return new JsonResponse(['data' => Present::subjectRecord($export($this->subject($request)))]);
    }

    /**
     * Remove the person, keep the arithmetic.
     *
     * The signals and the placements go. The affinities their behaviour
     * contributed to stay, because an affinity is a claim about a pair of
     * products held anonymous by the generation floor, and the count of them is
     * on the face of the answer rather than left to be discovered.
     */
    public function erase(Request $request, ForgetSubject $forget): JsonResponse
    {
        return new JsonResponse(['data' => Present::forgetReport($forget($this->subject($request)))]);
    }

    /**
     * Delete every signal whose retention window has closed.
     *
     * With no window configured this answers 503 by name and deletes nothing:
     * unknown is not zero. On success it also reports the subject-keyed signals
     * written before a window existed, which carry no expiry and which pruning
     * will never reach.
     */
    public function prune(PruneExpiredSignals $prune): JsonResponse
    {
        $report = $prune();

        return $report->refusal === null
            ? new JsonResponse(['data' => Present::prune($report)])
            : $this->refused($report->refusal);
    }

    private function subject(Request $request): string
    {
        return $this->namedSubject($this->validated($request, [
            'subject_ref' => ['required', 'string', 'max:255'],
        ]));
    }
}
