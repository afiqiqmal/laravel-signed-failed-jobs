<?php

declare(strict_types=1);

namespace Afiqiqmal\SignedFailedJobs\Tests\Fixtures;

use RuntimeException;

/**
 * Stands for an object an attacker plants: waking it proves that its payload was unserialized.
 */
final class Gadget
{
    public static bool $woken = false;

    public function __wakeup(): void
    {
        self::$woken = true;

        throw new RuntimeException('The gadget was unserialized.');
    }
}
