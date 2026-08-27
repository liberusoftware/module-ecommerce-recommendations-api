<?php

declare(strict_types=1);

namespace Liberu\Ecommerce\Recommendations\Api\Tests\Fixtures;

use Illuminate\Support\Carbon;
use Liberu\Ecommerce\Recommendations\Contracts\SignalSource;
use Liberu\Ecommerce\Recommendations\Data\Interaction;

final class FakeSignalSource implements SignalSource
{
    public ?Carbon $sawSince = null;

    public ?Carbon $sawUntil = null;

    /** @param  list<Interaction>  $offers */
    public function __construct(public array $offers = []) {}

    /** @return iterable<int, Interaction> */
    public function interactions(string $tenantId, Carbon $since, Carbon $until): iterable
    {
        $this->sawSince = $since;
        $this->sawUntil = $until;

        return $this->offers;
    }
}
