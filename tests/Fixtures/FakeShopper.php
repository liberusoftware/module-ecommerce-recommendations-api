<?php

declare(strict_types=1);

namespace Liberu\Ecommerce\Recommendations\Api\Tests\Fixtures;

use Liberu\Ecommerce\Recommendations\Contracts\ShopperContext;

final class FakeShopper implements ShopperContext
{
    /** @param  list<string>  $cart */
    public function __construct(public array $cart = []) {}

    /** @return list<string> */
    public function cartRefs(string $tenantId, string $subjectRef): array
    {
        return $this->cart;
    }
}
