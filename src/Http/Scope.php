<?php

declare(strict_types=1);

namespace Liberu\Ecommerce\Recommendations\Api\Http;

/**
 * Three abilities, split by whose records the caller reaches.
 *
 * `recommendations:platform-privacy` is named for what it is. Export and
 * erasure walk one person across **every** tenant, and `PruneExpiredSignals`
 * takes no tenant at all — see `docs/domain.md` §5. None of the three is a
 * merchant's ability.
 */
final class Scope
{
    public const READ = 'recommendations:read';

    public const OPERATE = 'recommendations:operate';

    public const PLATFORM_PRIVACY = 'recommendations:platform-privacy';

    /** @return list<string> */
    public static function all(): array
    {
        return [self::READ, self::OPERATE, self::PLATFORM_PRIVACY];
    }

    /**
     * The abilities that act for the credential holder and may never name a subject.
     *
     * @return list<string>
     */
    public static function selfOnly(): array
    {
        return [self::READ];
    }
}
